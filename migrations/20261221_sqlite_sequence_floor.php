<?php

/**
 * Safety floor for installations that ran the 1.3.0 SQLite FK rebuild before
 * sqlite_sequence preservation was added. Original deleted-ID counters cannot
 * be reconstructed without a pre-1.3.0 backup, but this migration guarantees
 * every AUTOINCREMENT counter is at least the current maximum existing ID.
 */
class SqliteSequenceFloor
{
    public function irreversible(): bool
    {
        return true;
    }

    private function quoteIdent(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function up(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return;
        }
        try {
            $seqStmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'");
            $hasSeq = $seqStmt !== false && $seqStmt->fetchColumn() !== false;
            if ($seqStmt !== false) {
                $seqStmt->closeCursor();
            }
            unset($seqStmt);
            if (!$hasSeq) {
                return;
            }
            $tablesStmt = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND sql IS NOT NULL");
            $tables = $tablesStmt !== false ? $tablesStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if ($tablesStmt !== false) {
                $tablesStmt->closeCursor();
            }
            unset($tablesStmt);
            foreach ($tables as $tableRow) {
                $table = (string)($tableRow['name'] ?? '');
                $sql = (string)($tableRow['sql'] ?? '');
                if ($table === '' || str_starts_with($table, 'sqlite_') || stripos($sql, 'AUTOINCREMENT') === false) {
                    continue;
                }
                $infoStmt = $pdo->query("PRAGMA table_info(" . $this->quoteIdent($table) . ")");
                $cols = $infoStmt !== false ? $infoStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                if ($infoStmt !== false) {
                    $infoStmt->closeCursor();
                }
                unset($infoStmt);
                $pk = null;
                foreach ($cols as $col) {
                    if ((int)($col['pk'] ?? 0) === 1) {
                        $pk = (string)$col['name'];
                        break;
                    }
                }
                if ($pk === null) {
                    continue;
                }
                $maxStmt = $pdo->query("SELECT MAX(" . $this->quoteIdent($pk) . ") FROM " . $this->quoteIdent($table));
                $maxId = $maxStmt !== false ? $maxStmt->fetchColumn() : null;
                if ($maxStmt !== false) {
                    $maxStmt->closeCursor();
                }
                unset($maxStmt);
                if ($maxId === null || $maxId === false) {
                    continue;
                }
                $maxId = (int)$maxId;
                $curStmt = $pdo->prepare("SELECT seq FROM sqlite_sequence WHERE name = ?");
                $curStmt->execute([$table]);
                $cur = $curStmt->fetchColumn();
                $curStmt->closeCursor();
                unset($curStmt);
                if ($cur === false) {
                    $pdo->prepare("INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)")->execute([$table, $maxId]);
                } elseif ((int)$cur < $maxId) {
                    $pdo->prepare("UPDATE sqlite_sequence SET seq = ? WHERE name = ?")->execute([$maxId, $table]);
                }
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Could not enforce sqlite_sequence floor: ' . $e->getMessage(), 0, $e);
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
