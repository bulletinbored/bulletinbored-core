<?php

/**
 * LanguageUpdateTest — language packs are checked, installed and updated by
 * UpdateManager, with the mirror index as the only source and blob SHA checks
 * on the downloaded bytes.
 */

require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../lib/PluginManager.php';
require_once __DIR__ . '/../lib/ThemeManager.php';
require_once __DIR__ . '/../lib/UpdateManager.php';

class LanguageStubFetcher extends UpdateFetcher
{
    /** @var array<string, string> */
    public array $responses = [];
    /** @var string[] */
    public array $requested = [];

    public function __construct()
    {
        parent::__construct(sys_get_temp_dir() . '/bb_lang_fetch_' . uniqid('', true));
    }

    public function httpGet(string $url, int $timeout = 10, ?string $token = null): ?string
    {
        $this->requested[] = $url;
        return $this->responses[$url] ?? null;
    }
}

function language_test_root(): string
{
    $root = sys_get_temp_dir() . '/bb_langtest_' . uniqid('', true);
    @mkdir($root . '/lang', 0755, true);
    @mkdir($root . '/data', 0755, true);
    @mkdir($root . '/plugins', 0755, true);
    @mkdir($root . '/themes/freshbored', 0755, true);
    file_put_contents($root . '/plugins.json', json_encode(['plugins' => []]));
    file_put_contents($root . '/themes.json', json_encode(['active' => 'freshbored']));
    file_put_contents($root . '/themes/freshbored/style.css', 'body{}');
    file_put_contents($root . '/themes/freshbored/manifest.json', json_encode(['name' => 'freshbored', 'version' => '1.0.0']));
    return $root;
}

function language_test_cleanup(string $root): void
{
    if (!is_dir($root)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($root);
}

function language_test_setup(string $localIt, string $remoteIt, array $extraCatalog = []): array
{
    $root = language_test_root();
    file_put_contents($root . '/lang/it.json', $localIt);

    $catalog = array_merge([
        'it' => [
            'sha' => UpdateManager::blobSha($remoteIt),
            'url' => 'langs/it.json',
            'file' => 'it.json',
        ],
    ], $extraCatalog);

    $fetcher = new LanguageStubFetcher();
    $fetcher->responses['https://mirror.test/langs.json'] = json_encode($catalog);
    $fetcher->responses['https://mirror.test/langs/it.json'] = $remoteIt;

    $manager = new UpdateManager($root . '/data/updates.json', null, null, 'https://mirror.test', $root, $fetcher);
    return [$root, $manager, $fetcher, $catalog];
}

function test_language_update_detection_and_catalog_validation(): Test
{
    $t = new Test('Language updates - detection, missing metadata and catalog validation');
    $de = json_encode(['hello' => 'Hallo']);
    $catalogExtra = [
        'de' => [
            'sha' => UpdateManager::blobSha($de),
            'url' => 'langs/de.json',
            'file' => 'de.json',
        ],
        'bad' => [
            'sha' => 'abc',
            'url' => '../bad.json',
            'file' => 'bad.json',
        ],
        'absolute' => [
            'sha' => 'abc',
            'url' => 'https://evil.example/absolute.json',
            'file' => 'absolute.json',
        ],
    ];
    [$root, $manager, $fetcher, $catalog] = language_test_setup(
        json_encode(['hello' => 'Ciao']),
        json_encode(['hello' => 'Buongiorno']),
        $catalogExtra
    );
    file_put_contents($root . '/lang/fr.json', json_encode(['hello' => 'Bonjour']));
    $fetcher->responses['https://mirror.test/langs/de.json'] = $de;

    try {
        $status = $manager->checkLanguages();
        $t->assertTrue('Installed language is detected', $status['it']['installed'] ?? false);
        $t->assertTrue('Missing lang-meta does not hide the local SHA', ($status['it']['local_sha'] ?? null) !== null);
        $t->assertEquals('Remote SHA reported', $catalog['it']['sha'], $status['it']['remote'] ?? null);
        $t->assertTrue('Different local/remote content is an update', $status['it']['update_available'] ?? false);
        $t->assertTrue('Remote-only pack is installable', $status['de']['installable'] ?? false);
        $t->assertFalse('Remote-only pack is not an update', $status['de']['update_available'] ?? true);
        $t->assertTrue('Local-only pack is installed', $status['fr']['installed'] ?? false);
        $t->assertNull('Local-only pack has no remote SHA', $status['fr']['remote']);
        $t->assertFalse('Traversal URL is rejected', isset($status['bad']));
        $t->assertFalse('Absolute URL is rejected', isset($status['absolute']));

        $available = $manager->getAvailableUpdate('languages', 'it');
        $t->assertEquals(
            'Manifest records the available language update',
            'https://mirror.test/langs/it.json',
            $available['url'] ?? null
        );

        // checkAll exposes languages next to core/plugins/themes.
        $pm = new PluginManager($root . '/plugins', $root . '/plugins.json');
        $tm = new ThemeManager($root . '/themes', $root . '/themes.json', 'freshbored');
        $results = $manager->checkAll('1.0.0', $pm, $tm);
        $t->assertTrue('checkAll includes language updates', $results['languages']['it']['update_available'] ?? false);
    } finally {
        language_test_cleanup($root);
    }

    return $t;
}

function test_language_update_applies_exact_verified_content(): Test
{
    $t = new Test('Language updates - verified download, atomic write and metadata');
    $remote = "{\n  \"hello\": \"Buongiorno\"\n}\n";
    [$root, $manager, $fetcher, $catalog] = language_test_setup(
        json_encode(['hello' => 'Ciao']),
        $remote
    );

    try {
        $sha = $catalog['it']['sha'];
        $t->assertTrue('Update applies', $manager->applyLanguageUpdate('it', $sha));
        $t->assertEquals('Downloaded bytes are stored unchanged', $remote, file_get_contents($root . '/lang/it.json'));
        $t->assertEquals('Language version recorded in manifest', $sha, $manager->getVersion('languages', 'it'));
        $meta = json_decode((string)file_get_contents($root . '/data/lang-meta.json'), true);
        $t->assertEquals('lang-meta.json records the applied SHA', $sha, $meta['it']['sha'] ?? null);

        $status = $manager->checkLanguages();
        $t->assertFalse('Updated language is no longer offered', $status['it']['update_available'] ?? true);
        $t->assertFalse('Applying the same update again is refused', $manager->applyLanguageUpdate('it'));

        $t->assertFalse('Stale expected SHA is refused', $manager->applyLanguageUpdate('it', str_repeat('0', 40)));
    } finally {
        language_test_cleanup($root);
    }

    return $t;
}

function test_language_update_checksum_and_content_failures_leave_file_untouched(): Test
{
    $t = new Test('Language updates - checksum mismatch and invalid content rejected');
    $original = json_encode(['hello' => 'Ciao']);
    [$root, $manager, $fetcher, $catalog] = language_test_setup(
        $original,
        json_encode(['hello' => 'Buongiorno'])
    );

    try {
        // Tampered download: published SHA no longer matches the bytes.
        $fetcher->responses['https://mirror.test/langs/it.json'] = json_encode(['hello' => 'Tampered']);
        $t->assertFalse('Checksum mismatch rejected', $manager->applyLanguageUpdate('it'));
        $t->assertEquals('Original file preserved after mismatch', $original, file_get_contents($root . '/lang/it.json'));
        $t->assertFalse('lang-meta not written on failure', is_file($root . '/data/lang-meta.json'));

        // Correct SHA over invalid JSON: the index itself is valid but the
        // payload is not a language file.
        $invalid = '{not json';
        $catalog['it']['sha'] = UpdateManager::blobSha($invalid);
        $fetcher->responses['https://mirror.test/langs.json'] = json_encode($catalog);
        $fetcher->responses['https://mirror.test/langs/it.json'] = $invalid;
        $manager->getLanguageCatalog(true);
        $t->assertFalse('Invalid JSON rejected', $manager->applyLanguageUpdate('it'));
        $t->assertEquals('Original file preserved after invalid JSON', $original, file_get_contents($root . '/lang/it.json'));

        $nonString = json_encode(['hello' => ['nested']]);
        $catalog['it']['sha'] = UpdateManager::blobSha($nonString);
        $fetcher->responses['https://mirror.test/langs.json'] = json_encode($catalog);
        $fetcher->responses['https://mirror.test/langs/it.json'] = $nonString;
        $manager->getLanguageCatalog(true);
        $t->assertFalse('Non-string translations rejected', $manager->applyLanguageUpdate('it'));
    } finally {
        language_test_cleanup($root);
    }

    return $t;
}

function test_language_install_from_verified_index(): Test
{
    $t = new Test('Language updates - install new pack and refuse overwrite');
    $de = json_encode(['hello' => 'Hallo']);
    [$root, $manager, $fetcher, $catalog] = language_test_setup(
        json_encode(['hello' => 'Ciao']),
        json_encode(['hello' => 'Buongiorno']),
        [
            'de' => [
                'sha' => UpdateManager::blobSha($de),
                'url' => 'langs/de.json',
                'file' => 'de.json',
            ],
        ]
    );
    $fetcher->responses['https://mirror.test/langs/de.json'] = $de;

    try {
        $t->assertTrue('New language installed', $manager->installLanguage('de'));
        $t->assertEquals('Installed bytes match', $de, file_get_contents($root . '/lang/de.json'));
        $t->assertFalse('Existing language is not overwritten by install', $manager->installLanguage('de'));
        $t->assertFalse('Unknown language cannot be installed', $manager->installLanguage('xx'));
        $t->assertFalse('Invalid language code rejected', $manager->installLanguage('../it'));
    } finally {
        language_test_cleanup($root);
    }

    return $t;
}

register_tests(
    'test_language_update_detection_and_catalog_validation',
    'test_language_update_applies_exact_verified_content',
    'test_language_update_checksum_and_content_failures_leave_file_untouched',
    'test_language_install_from_verified_index'
);
