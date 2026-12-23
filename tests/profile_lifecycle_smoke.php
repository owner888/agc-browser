<?php

// Explicit macOS integration smoke; no actual user profile or GUI clicks.
// php tests/profile_lifecycle_smoke.php ../myphp [named|private|permissions|auth|spaces|saved|blocker|extensions [--mv2]]
// php tests/profile_lifecycle_smoke.php ../myphp native-extensions <pinned codecs-5 archive> [uBO ZIP] [--store|--product]
// Builds a separate signed app with the real product classes and view.
declare(strict_types=1);

use MyPHP\Logger;
use MyPHP\Native\Build\{Cmd, Codesign};

$framework = realpath($argv[1] ?? (getenv('MYPHP_HOME') ?: __DIR__ . '/../../myphp'));
if (
    $framework === false
    || !is_file($framework . '/bin/myphp')
    || PHP_OS_FAMILY !== 'Darwin'
    || php_uname('m') !== 'arm64'
) {
    throw new RuntimeException('Profile lifecycle smoke needs a local macOS arm64 MyPHP checkout');
}
$scenario = $argv[2] ?? 'named';
if (!in_array(
    $scenario,
    ['named', 'private', 'permissions', 'auth', 'spaces', 'saved', 'blocker', 'extensions', 'native-extensions'],
    true,
)) {
    throw new RuntimeException('Unknown profile lifecycle scenario');
}
$private = $scenario === 'private';
$permissions = $scenario === 'permissions';
$auth = $scenario === 'auth';
$spaces = $scenario === 'spaces';
$saved = $scenario === 'saved';
$extensions = $scenario === 'extensions';
$blocker = $scenario === 'blocker';
$nativeExtensions = $scenario === 'native-extensions';
$extensionPhase = ($argv[3] ?? '') === '--mv2' ? 'extension-mv2' : 'extension-mv3';
$title = match ($scenario) {
    'private' => 'AGC Private Lifecycle Probe',
    'permissions' => 'AGC Permission Lifecycle Probe',
    'auth' => 'AGC Auth Lifecycle Probe',
    'spaces' => 'AGC Spaces Lifecycle Probe',
    'saved' => 'AGC Saved Lifecycle Probe',
    'extensions' => 'AGC Extension Lifecycle Probe',
    'blocker' => 'AGC Blocker Lifecycle Probe',
    'native-extensions' => 'AGC Native Extensions Probe',
    default => 'AGC Profile Lifecycle Probe',
};
require $framework . '/src/autoload.php';
Logger::console(true);
Logger::setLevel(Logger::INFO);
$root = rtrim(sys_get_temp_dir(), '/') . '/agc-browser-profile-smoke-' . bin2hex(random_bytes(8));
$server = null;
$exitCode = 0;
try {
    $project = $root . '/project';
    $data = $root . '/data';
    $out = $root . '/dist';
    if (!mkdir($project . '/src', 0700, true) || !mkdir($data, 0700)) {
        throw new RuntimeException('Cannot create isolated scratch project');
    }
    $srcRoot = realpath(__DIR__ . '/../src');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $srcRoot,
        FilesystemIterator::SKIP_DOTS,
    )) as $item) {
        if (!$item->isFile() || !str_ends_with($item->getFilename(), '.php')) {
            continue;
        }
        $rel = substr($item->getPathname(), strlen($srcRoot) + 1);
        $dst = $project . '/src/' . $rel;
        if (!is_dir(dirname($dst))) {
            mkdir(dirname($dst), 0700, true);
        }
        copy($item->getPathname(), $dst);
    }
    $localesRoot = realpath(__DIR__ . '/../locales');
    if ($localesRoot !== false && is_dir($localesRoot)) {
        mkdir($project . '/locales', 0700, true);
        foreach (new DirectoryIterator($localesRoot) as $item) {
            if ($item->isFile()) {
                copy($item->getPathname(), $project . '/locales/' . $item->getFilename());
            }
        }
    }
    foreach (['boot.php', 'view.php', 'settings.php'] as $source) {
        copy(__DIR__ . '/../' . $source, $project . '/' . $source);
    }
    copy(
        __DIR__ . match ($scenario) {
            'private' => '/private_lifecycle_app.php',
            'permissions' => '/permission_lifecycle_app.php',
            'auth' => '/auth_lifecycle_app.php',
            'spaces' => '/spaces_lifecycle_app.php',
            'saved' => '/saved_lifecycle_app.php',
            'extensions' => '/extension_lifecycle_app.php',
            'blocker' => '/blocker_lifecycle_app.php',
            'native-extensions' => '/native_extensions_lifecycle_app.php',
            default => '/profile_lifecycle_app.php',
        },
        $project . '/app.php',
    );
    file_put_contents($project . '/myphp.json', json_encode([
        'name' => $title,
        'identifier' => 'com.agc.browser.probe.' . ($scenario === 'named' ? 'profile' : $scenario),
        'version' => '0.0.1',
        'entry' => 'app.php',
        'chromium' => true,
        'chromiumLocales' => ['en', 'en_GB', 'zh_CN', 'zh_TW'],
        'macos' => [
            'infoPlist' => [
                'NSLocalNetworkUsageDescription' => 'Open websites on your local network, and let a website you approve connect to devices on it.',
                'NSBluetoothAlwaysUsageDescription' => 'Allow a website you approve to use Bluetooth, such as to sign in with a passkey on your phone.',
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    [, $foundIdentities] = Cmd::output(['security', 'find-identity', '-v', '-p', 'codesigning']);
    $sign = Codesign::identities($foundIdentities, Codesign::DEVELOPMENT)[0] ?? '-';
    if ($nativeExtensions) {
        $archive = realpath($argv[3] ?? '');
        if (!$archive || !is_file($archive)) {
            throw new RuntimeException('Specify the pinned codecs-5 archive');
        }
        putenv('MYPHP_CEF_CODECS5_ARCHIVE=' . $archive);
        mkdir($project . '/resources', 0700);
        $stage = ['python3', __DIR__ . '/../scripts/stage-bundled-blocker.py', $project . '/resources'];
        if (isset($argv[4])) {
            array_push($stage, '--archive', $argv[4]);
        }
        Cmd::run($stage);
    }
    Logger::info('Building separate profile lifecycle fixture', 'browser');
    Logger::info(
        trim(Cmd::run([
            PHP_BINARY,
            $framework . '/bin/myphp',
            'build',
            '-platform',
            'darwin/arm64',
            '-sign',
            $sign,
            '-skip-dmg',
            '-debug',
            '-o',
            $out,
            $project,
        ])),
        'browser',
    );
    $bundle = $out . '/darwin-arm64/' . $title . '.app';
    if ($nativeExtensions) {
        $candidate = $bundle . '/Contents/Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework';
        [, $exports] = Cmd::output(['nm', '-gU', $candidate]);
        if (
            !str_contains($exports, '_myphp_cef_bridge_webstore_install')
            || !str_contains($exports, '_myphp_cef_bridge_load_bundled_blocker')
        ) {
            throw new RuntimeException('CEF test binary is missing its extension bridge symbols');
        }
    }
    Cmd::run(['codesign', '--verify', '--deep', '--strict', $bundle]);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Cannot reserve loopback fixture port');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open(
        [
            PHP_BINARY,
            '-S',
            $address,
            match ($scenario) {
                'blocker' => __DIR__ . '/blocker_lifecycle_app.php',
                'extensions' => __DIR__ . '/extension_lifecycle_app.php',
                'native-extensions' => __DIR__ . '/native_extensions_lifecycle_app.php',
                'auth' => $framework . '/tests/cef_auth_fixture.php',
                'permissions' => $framework . '/tests/cef_permission_fixture.php',
                'saved' => $framework . '/tests/cef_navigation_fixture.php',
                default => $framework . '/tests/cef_profile_fixture.php',
            },
        ],
        [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $root . '/http.log', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    if ($server === false) {
        throw new RuntimeException('Cannot start loopback fixture');
    }
    register_shutdown_function(static function () use (&$server): void {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
            $server = null;
        }
    });
    $ready = false;
    for ($i = 0; $i < 30; ++$i) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        throw new RuntimeException('Loopback fixture not ready');
    }
    file_put_contents($data . '/app-settings', 'keep');
    $phases = match ($scenario) {
        'private' => ['private-in-session', 'private-restart'],
        'permissions' => ['permission-seed', 'permission-restore'],
        'auth' => ['auth'],
        'spaces' => ['spaces-seed', 'spaces-restore'],
        'saved' => ['saved-seed', 'saved-restore'],
        'blocker' => ['blocker-seed', 'blocker-restart'],
        'native-extensions' => match ($argv[5] ?? '') {
            '--store' => ['native-store'],
            '--product' => ['native-product', 'native-restart'],
            default => ['native-extensions'],
        },
        'extensions' => $extensionPhase === 'extension-mv2'
            ? ['extension-mv2']
            : ['extension-baseline', 'extension-mv3', 'extension-policy'],
        default => ['seed-reset', 'verify-reset-delete', 'verify-delete'],
    };
    $marker = match ($scenario) {
        'private' => 'AGC private lifecycle ',
        'permissions' => 'AGC permission lifecycle ',
        'auth' => 'AGC auth lifecycle ',
        'spaces' => 'AGC spaces lifecycle ',
        'saved' => 'AGC saved lifecycle ',
        'extensions' => 'AGC extension lifecycle ',
        'blocker' => 'AGC blocker lifecycle ',
        'native-extensions' => 'AGC native extensions lifecycle ',
        default => 'AGC profile lifecycle ',
    };
    foreach ($phases as $phase) {
        $log = $root . '/' . $phase . '.log';
        $process = proc_open(
            [$bundle . '/Contents/MacOS/' . $title, $data, 'http://' . $address . '/', $phase],
            [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('Cannot start isolated product fixture');
        }
        $deadline = hrtime(true) + 90_000_000_000;
        $timedOut = false;
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                usleep(500_000);
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                break;
            }
            usleep(100_000);
        }
        $code = proc_close($process);
        if (!$timedOut && $status['exitcode'] >= 0) {
            $code = $status['exitcode'];
        }
        $text = (string) file_get_contents($log);
        Logger::info(trim($text), 'browser');
        if (
            $timedOut
            || $code !== 0
            || str_contains($text, $marker . 'failed')
            || !str_contains($text, $marker . $phase . ' passed')
            || !str_contains($text, 'Chromium bundled runtime shutdown complete; handles 0, live handlers 0/0')
        ) {
            throw new RuntimeException('Product lifecycle phase failed: ' . $phase);
        }
        clearstatcache();
        $ids = json_decode((string) file_get_contents($data . '/ids.json'), true, flags: JSON_THROW_ON_ERROR);
        $profileRoot = $data . '/userData/Chromium';
        $target = $profileRoot . '/profile-' . $ids['work'];
        if ($phase === 'native-store' && glob($profileRoot . '/*/Extensions/ddkjiahejlhfcafbddmgiahcphecmpfh')) {
            throw new RuntimeException('Store fixture persisted an extension without consent');
        }
        if ($private || $permissions || $auth || $spaces || $saved || $extensions || $blocker || $nativeExtensions) {
            if (
                (glob($profileRoot . '/profile-*') ?: []) !== [$target]
                || !is_dir($profileRoot . '/Default')
                || file_get_contents($data . '/app-settings') !== 'keep'
            ) {
                throw new RuntimeException('Private window created unexpected profile storage');
            }
            continue;
        }
        $other = $profileRoot . '/profile-' . $ids['personal'];
        if (
            file_exists($target)
            || file_exists($target . '.reset-retired')
            || !is_dir($other)
            || !is_dir($profileRoot . '/Default')
            || file_get_contents($data . '/app-settings') !== 'keep'
        ) {
            throw new RuntimeException('Unexpected on-disk scope after ' . $phase);
        }
        $resultPath = $profileRoot . '.named-reset-result';
        $result = is_file($resultPath) ? json_decode((string) file_get_contents($resultPath), true) : null;
        if (
            $phase === 'verify-delete'
                ? $result !== null
                : !is_array($result)
                    || $result['id'] !== $ids['work']
                    || $result['completed'] !== true
                    || $result['deleteIdentity'] !== ($phase === 'verify-reset-delete')
        ) {
            throw new RuntimeException('Unexpected persisted result after ' . $phase);
        }
    }
    Logger::info(
        'AGC packaged ' . $scenario . ' profile lifecycle smoke passed; isolated settings preserved',
        'browser',
    );
} catch (Throwable $e) {
    Logger::error($e->getMessage() . '; isolated fixture/logs retained in ' . $root, 'browser');
    $exitCode = 1;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
}
exit($exitCode);
