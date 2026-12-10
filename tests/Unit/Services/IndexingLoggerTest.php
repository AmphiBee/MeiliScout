<?php

declare(strict_types=1);

namespace Pollora\MeiliScout\Tests\Unit\Services;

use Pollora\MeiliScout\Services\IndexingLogger;

require_once __DIR__.'/indexingDoubles.php';

const RUN_TOKEN = 'cccccccccccccccccccccccccccccccc';

/** The log file of the current session, as it is on disk. */
function logFile(string $directory): array
{
    return json_decode((string) file_get_contents("{$directory}/indexation-".RUN_TOKEN.'.json'), true);
}

/** No flush by elapsed time: the buffer alone decides. */
function freezeFlushClock(IndexingLogger $logger): void
{
    inject($logger, 'lastFlushTime', time() + 3600);
}

beforeEach(function () {
    freshIndexingState();
    $this->uploads = sys_get_temp_dir().'/meiliscout-logs-'.bin2hex(random_bytes(6));
    $this->directory = $this->uploads.'/meiliscout/logs';
    wpStub('wp_upload_dir', ['basedir' => $this->uploads]);
    wpStub('wp_generate_password', RUN_TOKEN);
    wpStub('wp_mkdir_p', fn (string $directory) => is_dir($directory) || mkdir($directory, 0o700, true));
    wpStub('delete_transient', function (string $key): bool {
        unset($GLOBALS['transients'][$key]);

        return true;
    });
});

afterEach(function () {
    if (is_dir($this->uploads)) {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->uploads);
    }

    restoreIndexingState();
});

it('is one instance for the request', function () {
    expect(IndexingLogger::getInstance())->toBe(IndexingLogger::getInstance());
});

it('opens a session with an unguessable token and an empty pending log', function () {
    $token = IndexingLogger::getInstance()->initializeSession();

    expect($token)->toBe(RUN_TOKEN)
        ->and(wpCalls('wp_generate_password'))->toBe([[32, false, false]])
        ->and(logFile($this->directory))->toMatchArray(['token' => RUN_TOKEN, 'status' => 'pending', 'end_time' => null, 'entries' => []])
        ->and($GLOBALS['transients'])->toBe([
            'meiliscout_indexing_token' => RUN_TOKEN,
            'meiliscout_indexing_log_path' => "{$this->directory}/indexation-".RUN_TOKEN.'.json',
        ])
        ->and(array_map(static fn (array $call) => $call[2], wpCalls('set_transient')))->toBe([3600, 3600]);
});

it('closes the new log directory to the web', function () {
    IndexingLogger::getInstance()->initializeSession();

    expect(file_get_contents("{$this->directory}/.htaccess"))->toContain('Deny from all')
        ->and(file_get_contents("{$this->directory}/index.php"))->toStartWith('<?php')
        ->and(file_get_contents("{$this->directory}/.gitignore"))->toStartWith("*\n");
});

it('writes where the meiliscout/log_directory filter says', function () {
    $GLOBALS['filters']['meiliscout/log_directory'] = $this->uploads.'/elsewhere';

    IndexingLogger::getInstance()->initializeSession();

    expect(is_file($this->uploads.'/elsewhere/indexation-'.RUN_TOKEN.'.json'))->toBeTrue()
        ->and(is_dir($this->directory))->toBeFalse();
});

it('deletes the logs older than a day when a session starts', function () {
    mkdir($this->directory, 0o700, true);
    touch("{$this->directory}/indexation-old.json", time() - 90000);
    touch("{$this->directory}/indexation-recent.json", time() - 3600);
    touch("{$this->directory}/other.json", time() - 90000);

    IndexingLogger::getInstance()->initializeSession();

    expect(is_file("{$this->directory}/indexation-old.json"))->toBeFalse()
        ->and(is_file("{$this->directory}/indexation-recent.json"))->toBeTrue()
        ->and(is_file("{$this->directory}/other.json"))->toBeTrue();
});

it('writes information by groups of five', function () {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();
    freezeFlushClock($logger);

    foreach (range(1, 4) as $number) {
        $logger->log('info', "step {$number}");
    }
    expect(logFile($this->directory)['entries'])->toBe([]);

    $logger->log('info', 'step 5');

    expect(array_column(logFile($this->directory)['entries'], 'message'))->toBe(['step 1', 'step 2', 'step 3', 'step 4', 'step 5']);
});

it('writes at once an error, a forced entry, or an entry after two quiet seconds', function (string $type, bool $force, int $age) {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();
    inject($logger, 'lastFlushTime', time() + 3600);
    if ($age > 0) {
        inject($logger, 'lastFlushTime', time() - $age);
    }

    $logger->log($type, 'now', $force);

    expect(logFile($this->directory)['entries'][0])->toMatchArray(['type' => $type, 'message' => 'now']);
})->with([
    'an error' => ['error', false, 0],
    'forced' => ['info', true, 0],
    'elapsed' => ['info', false, 2],
]);

it('records the progress and the final status of the run', function () {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();

    $logger->progress(['mode' => 'update']);
    expect(logFile($this->directory))->toMatchArray(['progress' => ['mode' => 'update'], 'status' => 'pending']);

    $logger->complete('error');
    expect(logFile($this->directory)['status'])->toBe('error')
        ->and(logFile($this->directory)['end_time'])->toBeString();
});

it('writes nothing without a session', function () {
    $logger = IndexingLogger::getInstance();

    $logger->log('error', 'lost');
    $logger->complete();

    expect(is_dir($this->uploads))->toBeFalse();
});

it('gives the log of the current session to whoever holds its token', function () {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();

    expect($logger->getToken())->toBe(RUN_TOKEN)
        ->and($logger->isValidToken(RUN_TOKEN))->toBeTrue()
        ->and($logger->getLogByToken(RUN_TOKEN)['status'])->toBe('pending')
        ->and($logger->getCurrentLog()['token'])->toBe(RUN_TOKEN);
});

it('reads the token of a session another request opened', function () {
    $GLOBALS['transients']['meiliscout_indexing_token'] = RUN_TOKEN;

    expect(IndexingLogger::getInstance()->getToken())->toBe(RUN_TOKEN);
});

it('refuses a token that is not the one of the session', function (string $token) {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();

    expect($logger->isValidToken($token))->toBeFalse()
        ->and($logger->getLogByToken($token))->toBeNull();
})->with([
    'another token' => [str_repeat('a', 32)],
    'too short' => [substr(RUN_TOKEN, 1)],
    'with a path' => ['../'.substr(RUN_TOKEN, 3)],
    'with a newline' => [RUN_TOKEN."\n"],
    'empty' => [''],
]);

it('refuses a well formed token when no session is open', function () {
    $logger = IndexingLogger::getInstance();

    expect($logger->isValidToken(RUN_TOKEN))->toBeFalse()
        ->and($logger->getLogByToken(RUN_TOKEN))->toBeNull()
        ->and($logger->getCurrentLog())->toBeNull()
        ->and($logger->getToken())->toBeNull();
});

it('gives no log when the file is gone or is not the session\'s', function (?string $content) {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();
    $path = "{$this->directory}/indexation-".RUN_TOKEN.'.json';
    $content === null ? unlink($path) : file_put_contents($path, $content);

    expect($logger->getLogByToken(RUN_TOKEN))->toBeNull();
})->with([
    'gone' => [null],
    'not JSON' => ['not json'],
    'no token' => ['{"status":"completed"}'],
    'another session' => ['{"token":"'.str_repeat('b', 32).'"}'],
]);

it('forgets a cleared session', function () {
    $logger = IndexingLogger::getInstance();
    $logger->initializeSession();
    $before = logFile($this->directory);

    $logger->clearSession();
    $logger->log('error', 'after');

    expect($logger->getToken())->toBeNull()
        ->and($GLOBALS['transients'])->toBe([])
        ->and(logFile($this->directory))->toBe($before);
});
