<?php

/**
 * Migration: 20261219_enforce_sqlite_foreign_keys.php
 *
 * SQLite cannot add foreign keys with ALTER TABLE, so installations created
 * before the constraints were declared in the initial schema run without any
 * referential integrity. This migration rebuilds each affected table using
 * the documented SQLite table-rebuild procedure:
 *
 *   1. PRAGMA foreign_keys = OFF (outside the transaction)
 *   2. clean up pre-existing orphan rows according to the FK action
 *   3. create a replacement table with the missing FK clauses
 *   4. copy all columns, drop the old table, rename the replacement
 *   5. recreate indexes/triggers and verify with PRAGMA foreign_key_check
 *   6. PRAGMA foreign_keys = ON
 *
 * Existing columns (including ones added by plugins or later migrations) are
 * preserved verbatim because the new DDL is derived from sqlite_master.
 */
class EnforceSqliteForeignKeys
{
    public function irreversible(): bool
    {
        return false;
    }

    public function useTransaction(PDO $pdo): bool
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
    }

    /**
     * @return array<string, array<int, array{0:string,1:string,2:string,3:string,4:string,5:string}>>
     *   table => [[constraint, column, refTable, refColumn, onDelete, onUpdate], ...]
     */
    private function specs(): array
    {
        return [
            'threads' => [
                ['fk_threads_category', 'category_id', 'categories', 'id', 'SET NULL', 'CASCADE'],
                ['fk_threads_user', 'user_id', 'users', 'id', 'SET NULL', 'CASCADE'],
            ],
            'posts' => [
                ['fk_posts_thread', 'thread_id', 'threads', 'id', 'CASCADE', 'CASCADE'],
                ['fk_posts_user', 'user_id', 'users', 'id', 'SET NULL', 'CASCADE'],
            ],
            'uploads' => [
                ['fk_uploads_thread', 'thread_id', 'threads', 'id', 'CASCADE', 'CASCADE'],
                ['fk_uploads_post', 'post_id', 'posts', 'id', 'CASCADE', 'CASCADE'],
                ['fk_uploads_user', 'user_id', 'users', 'id', 'SET NULL', 'CASCADE'],
            ],
            'thread_watchers' => [
                ['fk_watchers_thread', 'thread_id', 'threads', 'id', 'CASCADE', 'CASCADE'],
                ['fk_watchers_user', 'user_id', 'users', 'id', 'CASCADE', 'CASCADE'],
            ],
            'notifications' => [
                ['fk_notifications_user', 'user_id', 'users', 'id', 'CASCADE', 'CASCADE'],
            ],
            'private_messages' => [
                ['fk_pm_sender', 'sender_id', 'users', 'id', 'CASCADE', 'CASCADE'],
                ['fk_pm_recipient', 'recipient_id', 'users', 'id', 'CASCADE', 'CASCADE'],
            ],
            'email_verifications' => [
                ['fk_ev_user', 'user_id', 'users', 'id', 'CASCADE', 'CASCADE'],
            ],
            'password_resets' => [
                ['fk_pr_user', 'user_id', 'users', 'id', 'CASCADE', 'CASCADE'],
            ],
        ];
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        unset($stmt);
        return $found;
    }

    /**
     * Existing foreign keys keyed by "column|refTable|refColumn".
     *
     * @return array<string, bool>
     */
    private function existingKeys(PDO $pdo, string $table): array
    {
        $keys = [];
        try {
            $stmt = $pdo->query("PRAGMA foreign_key_list(" . $this->quoteIdent($table) . ")");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            unset($stmt);
            foreach ($rows as $row) {
                $from = strtolower((string)($row['from'] ?? ''));
                $refTable = strtolower((string)($row['table'] ?? ''));
                $to = strtolower((string)($row['to'] ?? ''));
                $keys[$from . '|' . $refTable . '|' . $to] = true;
            }
        } catch (Throwable $e) {
            return [];
        }
        return $keys;
    }

    private function quoteIdent(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * Clean up orphan rows according to the action the FK would take.
     */
    private function cleanOrphans(PDO $pdo, string $table, string $column, string $refTable, string $refColumn, string $onDelete): void
    {
        $sql = "SELECT COUNT(*) FROM {$this->quoteIdent($table)} t
                LEFT JOIN {$this->quoteIdent($refTable)} r ON t.{$this->quoteIdent($column)} = r.{$this->quoteIdent($refColumn)}
                WHERE t.{$this->quoteIdent($column)} IS NOT NULL AND r.{$this->quoteIdent($refColumn)} IS NULL";
        $stmt = $pdo->query($sql);
        $count = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        unset($stmt);
        if ($count <= 0) {
            return;
        }
        if (strtoupper($onDelete) === 'SET NULL') {
            $pdo->exec("UPDATE {$this->quoteIdent($table)} SET {$this->quoteIdent($column)} = NULL
                        WHERE {$this->quoteIdent($column)} IS NOT NULL
                          AND {$this->quoteIdent($column)} NOT IN (SELECT {$this->quoteIdent($refColumn)} FROM {$this->quoteIdent($refTable)})");
        } else {
            $pdo->exec("DELETE FROM {$this->quoteIdent($table)}
                        WHERE {$this->quoteIdent($column)} IS NOT NULL
                          AND {$this->quoteIdent($column)} NOT IN (SELECT {$this->quoteIdent($refColumn)} FROM {$this->quoteIdent($refTable)})");
        }
        error_log("EnforceSqliteForeignKeys: cleaned {$count} orphan row(s) in {$table}.{$column}");
    }

    private function rebuildTable(PDO $pdo, string $table, array $missingFks): void
    {
        $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        $createSql = $stmt->fetchColumn();
        if (!is_string($createSql) || trim($createSql) === '') {
            return;
        }

        $tmp = $table . '__bb_fk_new';
        $quotedTable = preg_quote($table, '/');
        $newSql = preg_replace(
            '/^\\s*CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?(?:"' . $quotedTable . '"|`' . $quotedTable . '`|\\[' . $quotedTable . '\\]|' . $quotedTable . ')/i',
            'CREATE TABLE ' . $this->quoteIdent($tmp),
            $createSql,
            1
        );
        if (!is_string($newSql) || $newSql === $createSql) {
            throw new RuntimeException("Cannot rewrite CREATE TABLE for {$table}");
        }

        $close = strrpos($newSql, ')');
        if ($close === false) {
            throw new RuntimeException("Malformed CREATE TABLE for {$table}");
        }
        $fkSql = '';
        foreach ($missingFks as $spec) {
            [$constraint, $column, $refTable, $refColumn, $onDelete, $onUpdate] = $spec;
            $fkSql .= ",\n                FOREIGN KEY ({$this->quoteIdent($column)}) REFERENCES {$this->quoteIdent($refTable)}({$this->quoteIdent($refColumn)}) ON DELETE {$onDelete} ON UPDATE {$onUpdate}";
        }
        $newSql = substr($newSql, 0, $close) . $fkSql . substr($newSql, $close);

        $columns = [];
        $infoStmt = $pdo->query("PRAGMA table_info(" . $this->quoteIdent($table) . ")");
        $colRows = $infoStmt->fetchAll(PDO::FETCH_ASSOC);
        $infoStmt->closeCursor();
        unset($infoStmt);
        foreach ($colRows as $col) {
            $columns[] = $this->quoteIdent((string)$col['name']);
        }
        if ($columns === []) {
            return;
        }

        $colList = implode(', ', $columns);
        $newSqlFinal = $newSql;
        unset($stmt, $createSql, $newSql);
        $pdo->exec($newSqlFinal);
        $pdo->exec("INSERT INTO {$this->quoteIdent($tmp)} ({$colList}) SELECT {$colList} FROM {$this->quoteIdent($table)}");
        $pdo->exec("DROP TABLE {$this->quoteIdent($table)}");
        $pdo->exec("ALTER TABLE {$this->quoteIdent($tmp)} RENAME TO {$this->quoteIdent($table)}");
    }

    private function recreateIndexesAndTriggers(PDO $pdo, string $table, array $saved): void
    {
        foreach ($saved as $item) {
            try {
                $pdo->exec($item['sql']);
            } catch (Throwable $e) {
                throw new RuntimeException('EnforceSqliteForeignKeys: cannot recreate ' . $item['type'] . ' ' . $item['name'] . ': ' . $e->getMessage(), 0, $e);
            }
        }
    }

    private function saveIndexesAndTriggers(PDO $pdo, string $table): array
    {
        $stmt = $pdo->prepare("SELECT type, name, sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL");
        $stmt->execute([$table]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows ?: [];
    }

    public function up(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return;
        }

        $specs = $this->specs();
        $toRebuild = [];
        foreach ($specs as $table => $fks) {
            if (!$this->tableExists($pdo, $table)) {
                continue;
            }
            $existing = $this->existingKeys($pdo, $table);
            $missing = [];
            foreach ($fks as $spec) {
                $key = strtolower($spec[1] . '|' . $spec[2] . '|' . $spec[3]);
                if (!isset($existing[$key])) {
                    $missing[] = $spec;
                }
            }
            if ($missing !== []) {
                $toRebuild[$table] = $missing;
            }
        }

        if ($toRebuild === []) {
            $pdo->exec('PRAGMA foreign_keys = ON');
            return;
        }

        // Preserve sqlite_sequence counters: rebuilding copies only existing
        // rows, which would otherwise lower AUTOINCREMENT counters and allow
        // deleted IDs to be reused.
        $savedSequences = [];
        try {
            $seqStmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'");
            $hasSeqTable = $seqStmt !== false && $seqStmt->fetchColumn() !== false;
            if ($seqStmt !== false) {
                $seqStmt->closeCursor();
            }
            unset($seqStmt);
            if ($hasSeqTable) {
                $seqRowsStmt = $pdo->query('SELECT name, seq FROM sqlite_sequence');
                $seqRows = $seqRowsStmt !== false ? $seqRowsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                if ($seqRowsStmt !== false) {
                    $seqRowsStmt->closeCursor();
                }
                unset($seqRowsStmt);
                foreach ($seqRows as $seqRow) {
                    $savedSequences[(string)$seqRow['name']] = (int)$seqRow['seq'];
                }
            }
        } catch (Throwable $e) {
            $savedSequences = [];
        }

        $wasInTransaction = $pdo->inTransaction();
        if (!$wasInTransaction) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->beginTransaction();
        } else {
            $pdo->exec('PRAGMA defer_foreign_keys = ON');
        }

        try {
            foreach ($specs as $table => $fks) {
                if (!$this->tableExists($pdo, $table)) {
                    continue;
                }
                foreach ($fks as $spec) {
                    [$constraint, $column, $refTable, $refColumn, $onDelete] = $spec;
                    if (!$this->tableExists($pdo, $refTable)) {
                        continue;
                    }
                    $this->cleanOrphans($pdo, $table, $column, $refTable, $refColumn, $onDelete);
                }
            }

            // Preserve indexes/triggers before dropping the old tables.
            $saved = [];
            foreach (array_keys($toRebuild) as $table) {
                $saved[$table] = $this->saveIndexesAndTriggers($pdo, $table);
            }
            foreach ($toRebuild as $table => $missing) {
                $this->rebuildTable($pdo, $table, $missing);
            }
            foreach ($saved as $table => $items) {
                $this->recreateIndexesAndTriggers($pdo, $table, $items);
            }

            // Restore AUTOINCREMENT counters to at least their previous value.
            if ($savedSequences !== []) {
                try {
                    $current = [];
                    $curStmt = $pdo->query('SELECT name, seq FROM sqlite_sequence');
                    $curRows = $curStmt !== false ? $curStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                    if ($curStmt !== false) {
                        $curStmt->closeCursor();
                    }
                    unset($curStmt);
                    foreach ($curRows as $row) {
                        $current[(string)$row['name']] = (int)$row['seq'];
                    }
                    foreach ($savedSequences as $table => $oldSeq) {
                        if (!isset($toRebuild[$table])) {
                            continue;
                        }
                        $target = max($oldSeq, $current[$table] ?? 0);
                        if ($target <= 0) {
                            continue;
                        }
                        $del = $pdo->prepare('DELETE FROM sqlite_sequence WHERE name = ?');
                        $del->execute([$table]);
                        $ins = $pdo->prepare('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)');
                        $ins->execute([$table, $target]);
                    }
                } catch (Throwable $e) {
                    throw new RuntimeException('SQLite foreign-key rebuild failed to preserve sqlite_sequence: ' . $e->getMessage(), 0, $e);
                }
            }

            $fkStmt = $pdo->query('PRAGMA foreign_key_check');
            $violations = $fkStmt->fetchAll(PDO::FETCH_ASSOC);
            $fkStmt->closeCursor();
            unset($fkStmt);
            if ($violations !== []) {
                throw new RuntimeException('SQLite foreign_key_check failed after rebuild: ' . json_encode(array_slice($violations, 0, 5)));
            }

            if (!$wasInTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if (!$wasInTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            if (!$wasInTransaction) {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    public function down(PDO $pdo): void
    {
        // Constraints are part of the correctness of the schema; keep them.
    }
}
