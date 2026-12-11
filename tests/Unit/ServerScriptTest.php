<?php

namespace Tum\SystemReporter\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * bin/tum-system-report: Payload aus einem Fixture-Root, Versand gegen den
 * PHP-Testserver, Fehlerfälle. Läuft nur auf Linux/macOS mit bash.
 */
class ServerScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || ! is_executable('/bin/bash')) {
            $this->markTestSkipped('bash nötig');
        }
        $this->root = sys_get_temp_dir().'/sr-script-'.bin2hex(random_bytes(6));
        foreach (['etc', 'proc', 'var/run', 'var/log/apt', 'usr/share/update-notifier', 'bin'] as $dir) {
            mkdir($this->root.'/'.$dir, 0777, true);
        }
        file_put_contents($this->root.'/etc/os-release', "PRETTY_NAME=\"Ubuntu 24.04.1 LTS \\\"Noble\\\"\"\nID=ubuntu\nVERSION_ID=\"24.04\"\nVERSION=\"24.04.1 LTS (Noble Numbat)\"\n");
        file_put_contents($this->root.'/etc/hostname', "web01.example.tum.de\n");
        file_put_contents($this->root.'/proc/uptime', "86400.55 1000.00\n");
        touch($this->root.'/var/run/reboot-required');
        touch($this->root.'/var/log/apt/history.log', 1_700_000_000);

        // Ersatz für apt-get: zwei Updates, eines davon aus security.
        file_put_contents($this->root.'/bin/apt-get', "#!/bin/sh\ncat <<'X'\nReading package lists...\nInst openssl [3.0.13-0ubuntu3.1] (3.0.13-0ubuntu3.4 Ubuntu:24.04/noble-security [amd64])\nInst curl [8.5.0-2ubuntu10.1] (8.5.0-2ubuntu10.6 Ubuntu:24.04/noble-updates [amd64])\nConf openssl\nX\n");
        chmod($this->root.'/bin/apt-get', 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf '.escapeshellarg($this->root));
        }
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runScript(array $args, array $env = []): array
    {
        $env += [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TUM_SYSTEM_REPORT_ROOT' => $this->root,
            'TUM_SYSTEM_REPORT_APT_GET' => $this->root.'/bin/apt-get',
        ];
        $cmd = array_merge([dirname(__DIR__, 2).'/bin/tum-system-report'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return ['exit' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function test_dry_run_payload(): void
    {
        $result = $this->runScript(['--dry-run']);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('tum.system-report/v2', $payload['schema']);
        $this->assertSame('tum/system-report.sh', $payload['reporter']['name']);
        $this->assertSame('web01.example.tum.de', $payload['instance']['hostname']);
        $this->assertSame('ubuntu', $payload['os']['id']);
        $this->assertSame('24.04', $payload['os']['version_id']);
        $this->assertSame('24.04.1', $payload['os']['point_release']);
        $this->assertSame('Ubuntu 24.04.1 LTS \"Noble\"', $payload['os']['pretty_name'], 'Anführungszeichen werden escaped');
        $this->assertSame(86400, $payload['os']['uptime_s']);
        $this->assertSame([
            'source' => 'apt',
            'pending' => 2,
            'security_pending' => 1,
            'reboot_required' => true,
            'last_upgrade_at' => '2023-11-14T22:13:20Z',
        ], $payload['os']['patch']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $payload['reported_at']);
        $this->assertArrayNotHasKey('collect_errors', $payload);
    }

    public function test_debian_point_release_and_testing_without_one(): void
    {
        file_put_contents($this->root.'/etc/os-release', "ID=debian\nVERSION_ID=\"13\"\n");
        file_put_contents($this->root.'/etc/debian_version', "13.8\n");
        $payload = json_decode($this->runScript(['--dry-run'])['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('13.8', $payload['os']['point_release']);

        file_put_contents($this->root.'/etc/debian_version', "trixie/sid\n");
        $payload = json_decode($this->runScript(['--dry-run'])['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('point_release', $payload['os']);
    }

    public function test_failing_package_manager_is_reported_as_collect_error(): void
    {
        file_put_contents($this->root.'/bin/apt-get', "#!/bin/sh\nexit 100\n");

        $result = $this->runScript(['--dry-run']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('patch', $payload['os']);
        $this->assertSame(['os.patch: apt-get failed'], $payload['collect_errors']);
    }

    public function test_dnf_counts_packages_once(): void
    {
        // repoquery: eine Zeile je Paket, auch bei mehreren Architekturen doppelt
        file_put_contents($this->root.'/bin/dnf', <<<'SH'
#!/bin/sh
case "$*" in
  *repoquery*) printf 'kernel-core.x86_64\nopenssl-libs.x86_64\nopenssl-libs.x86_64\nvery-long-package-name-that-dnf-would-wrap.noarch\n' ;;
  *updateinfo*) if [ -n "$DNF5" ]; then
      printf 'Name Type Severity Package Issued\nRHSA-2026:1 security Important openssl-libs-3.0.7-28.el9.x86_64 2026-01-01\nRHSA-2026:2 security Moderate openssl-libs-3.0.7-28.el9.x86_64 2026-01-02\n'
    else
      printf 'RHSA-2026:1 Important/Sec. openssl-libs-1:3.0.7-28.el9.x86_64\nRHSA-2026:3 Moderate/Sec. kernel-core-5.14.0-503.el9.x86_64\n'
    fi ;;
  *) exit 1 ;;
esac
SH);
        chmod($this->root.'/bin/dnf', 0755);

        foreach (['' => 2, '1' => 1] as $dnf5 => $security) {
            $result = $this->runScript(['--dry-run'], [
                'TUM_SYSTEM_REPORT_APT_GET' => '',
                'TUM_SYSTEM_REPORT_DNF' => $this->root.'/bin/dnf',
                'DNF5' => (string) $dnf5,
            ]);
            $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('dnf', $payload['os']['patch']['source']);
            $this->assertSame(3, $payload['os']['patch']['pending']);
            $this->assertSame($security, $payload['os']['patch']['security_pending'], $dnf5 === '' ? 'dnf 4' : 'dnf 5');
        }
    }

    public function test_truncation_keeps_utf8_valid_without_lang(): void
    {
        file_put_contents($this->root.'/etc/os-release', 'PRETTY_NAME="'.str_repeat('a', 149).'äöü"'."\nID=debian\n");

        $result = $this->runScript(['--dry-run'], ['LANG' => '', 'LC_ALL' => '']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(str_repeat('a', 149).'ä', $payload['os']['pretty_name']);
    }

    public function test_composer_packages_of_non_laravel_apps(): void
    {
        // App 1: installiert (installed.json mit dev-Paketen)
        mkdir($this->root.'/srv/wordpress/vendor/composer', 0777, true);
        file_put_contents($this->root.'/srv/wordpress/vendor/composer/installed.json', json_encode([
            'packages' => [
                ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.2', 'dist' => ['url' => 'https://secret.example/x']],
                ['name' => 'phpunit/phpunit', 'version' => '11.0.0'],
                ['name' => 'acme/branch', 'version' => 'dev-main'],
            ],
            'dev-package-names' => ['phpunit/phpunit'],
        ]));
        // App 2: nur composer.lock
        mkdir($this->root.'/srv/symfony', 0777, true);
        file_put_contents($this->root.'/srv/symfony/composer.lock', json_encode([
            'packages' => [['name' => 'symfony/http-kernel', 'version' => 'v6.4.1'], ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.2']],
            'packages-dev' => [['name' => 'symfony/debug-bundle', 'version' => 'v6.4.0']],
        ]));

        $result = $this->runScript([
            '--dry-run',
            '--php', PHP_BINARY,
            '--composer', $this->root.'/srv/wordpress',
            '--composer', $this->root.'/srv/symfony',
            '--composer', $this->root.'/srv/fehlt',
        ]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.2'],
            ['name' => 'symfony/http-kernel', 'version' => 'v6.4.1'],
        ], $payload['packages']['composer']);
        $this->assertContains('packages', $payload['reporter']['capabilities']);
        $this->assertSame(['packages.composer[3]: no composer.lock'], $payload['collect_errors']);
        $this->assertStringNotContainsString('/srv/', $result['stdout'], 'keine Pfade im Payload');
        $this->assertStringNotContainsString('secret.example', $result['stdout']);
    }

    public function test_without_composer_option_no_packages_are_sent(): void
    {
        $payload = json_decode($this->runScript(['--dry-run'])['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('packages', $payload);
        $this->assertNotContains('packages', $payload['reporter']['capabilities']);
    }

    public function test_missing_php_is_a_collect_error(): void
    {
        mkdir($this->root.'/srv/app', 0777, true);
        $result = $this->runScript(['--dry-run', '--php', '/nonexistent/php', '--composer', $this->root.'/srv/app']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['packages.composer: php not found'], $payload['collect_errors']);
    }

    public function test_wordpress_core_plugins_and_themes(): void
    {
        $wp = $this->root.'/srv/wp';
        $files = [
            'wp-includes/version.php' => "<?php\n/**\n * @global string \$wp_version\n */\n\$wp_version = '6.7.1';\n",
            // Würde beim Ausführen abbrechen: das Skript darf ihn nur lesen.
            'wp-content/plugins/akismet/akismet.php' => "<?php\n/**\n * Plugin Name: Akismet Anti-spam\n * Version: 5.3.5\n */\nexit(1);\n",
            'wp-content/plugins/akismet/index.php' => "<?php\n// Silence is golden.\n",
            'wp-content/plugins/hello.php' => "<?php\n/*\nPlugin Name: Hello Dolly\nVersion: 1.7.2\n*/\n",
            'wp-content/plugins/ohne-version/ohne-version.php' => "<?php\n/* Plugin Name: Ohne Version */\n",
            'wp-content/plugins/kein-plugin.php' => "<?php\n// kein Header\n",
            'wp-content/mu-plugins/loader.php' => "<?php\n/**\n * Plugin Name: Loader\n * Version: 2.0\n */\n",
            'wp-content/themes/twentytwentyfive/style.css' => "/*\nTheme Name: Twenty Twenty-Five\nVersion: 1.0 */\n",
            'wp-content/themes/kaputt/style.css' => "/* Theme Name: Kaputt\nVersion: <script> */\n",
        ];
        foreach ($files as $file => $content) {
            @mkdir(dirname($wp.'/'.$file), 0777, true);
            file_put_contents($wp.'/'.$file, $content);
        }

        $result = $this->runScript(['--dry-run', '--php', PHP_BINARY, '--wordpress', $wp]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['name' => 'wordpress', 'version' => '6.7.1'], $payload['app']['framework']);
        $this->assertSame(['version' => PHP_VERSION, 'sapi' => 'cli'], $payload['runtime']['php']);
        $this->assertSame([
            ['type' => 'mu-plugin', 'name' => 'loader', 'version' => '2.0'],
            ['type' => 'plugin', 'name' => 'akismet', 'version' => '5.3.5'],
            ['type' => 'plugin', 'name' => 'hello', 'version' => '1.7.2'],
            ['type' => 'theme', 'name' => 'twentytwentyfive', 'version' => '1.0'],
        ], $payload['packages']['wordpress']);
        $this->assertContains('runtime', $payload['reporter']['capabilities']);
        $this->assertContains('packages', $payload['reporter']['capabilities']);
        $this->assertArrayNotHasKey('collect_errors', $payload);
        $this->assertStringNotContainsString($this->root, $result['stdout'], 'keine Pfade im Payload');
    }

    public function test_joomla_core_version_and_third_party_extensions(): void
    {
        $j = $this->root.'/srv/joomla';
        $manifest = fn (string $type, string $author, string $version) => "<?xml version=\"1.0\"?>\n<extension type=\"{$type}\" method=\"upgrade\">\n\t<name>x</name>\n\t<author>{$author}</author>\n\t<version>{$version}</version>\n</extension>\n";
        $files = [
            'libraries/src/Version.php' => "<?php\nfinal class Version\n{\n    public const MAJOR_VERSION = 5;\n    public const MINOR_VERSION = 4;\n    public const PATCH_VERSION = 3;\n    public const EXTRA_VERSION = '';\n}\n",
            'administrator/components/com_content/content.xml' => $manifest('component', 'Joomla! Project', '5.4.3'),
            'administrator/components/com_akeebabackup/akeebabackup.xml' => $manifest('component', 'Akeeba Ltd', '9.9.1'),
            'administrator/modules/mod_login/mod_login.xml' => $manifest('module', 'Joomla! Project', '5.4.3'),
            'modules/mod_foo/mod_foo.xml' => $manifest('module', 'Foo GmbH', '1.2.0'),
            'plugins/system/sef/sef.xml' => $manifest('plugin', 'Joomla! Project', '5.4.3'),
            'plugins/system/jce/jce.xml' => $manifest('plugin', 'Ryan Demmer', '2.9.80'),
            'templates/cassiopeia/templateDetails.xml' => $manifest('template', 'Joomla! Project', '1.0'),
            'templates/yootheme/templateDetails.xml' => $manifest('template', 'YOOtheme', '4.5.10'),
            'administrator/manifests/packages/pkg_akeebabackup.xml' => $manifest('package', 'Akeeba Ltd', '9.9.1'),
            // Mitgelieferte Fremdbibliothek: Kern laut ExtensionHelper.
            'plugins/editors/tinymce/tinymce.xml' => $manifest('plugin', 'Tiny Technologies, Inc', '6.8.4'),
            'libraries/src/Extension/ExtensionHelper.php' => "<?php\nclass ExtensionHelper\n{\n    protected static \$coreExtensions = [\n        ['component', 'com_content', '', 1],\n        ['plugin', 'tinymce', 'editors', 0],\n    ];\n}\n",
            // Kern laut Copyright (Joomla 3 ohne ExtensionHelper-Eintrag).
            'templates/protostar/templateDetails.xml' => str_replace('</extension>', "\t<copyright>Copyright (C) 2005 - 2020 Open Source Matters, Inc.</copyright>\n</extension>", $manifest('template', 'Kyle Ledbetter', '1.0')),
            // Gleicher Name in Website und Backend: beide melden.
            'administrator/modules/mod_foo/mod_foo.xml' => $manifest('module', 'Foo GmbH', '1.0.0'),
        ];
        foreach ($files as $file => $content) {
            @mkdir(dirname($j.'/'.$file), 0777, true);
            file_put_contents($j.'/'.$file, $content);
        }

        $result = $this->runScript(['--dry-run', '--php', PHP_BINARY, '--joomla', $j]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['name' => 'joomla', 'version' => '5.4.3'], $payload['app']['framework']);
        $this->assertSame([
            ['type' => 'component', 'name' => 'com_akeebabackup', 'version' => '9.9.1'],
            ['type' => 'module', 'name' => 'mod_foo', 'version' => '1.2.0'],
            ['type' => 'module', 'name' => 'mod_foo', 'version' => '1.0.0', 'client' => 'administrator'],
            ['type' => 'package', 'name' => 'pkg_akeebabackup', 'version' => '9.9.1'],
            ['type' => 'plugin', 'name' => 'plg_system_jce', 'version' => '2.9.80'],
            ['type' => 'template', 'name' => 'yootheme', 'version' => '4.5.10'],
        ], $payload['packages']['joomla'], 'ohne Kernerweiterungen');
        $this->assertArrayNotHasKey('collect_errors', $payload);
    }

    public function test_wordpress_bedrock_layout_and_php_warnings_on_stdout(): void
    {
        // Bedrock: Kern in web/wp, Inhalte in web/app.
        $web = $this->root.'/srv/bedrock/web';
        @mkdir($web.'/wp/wp-includes', 0777, true);
        @mkdir($web.'/app/themes/sage', 0777, true);
        file_put_contents($web.'/wp/wp-includes/version.php', "<?php\n\$wp_version = '6.8';\n");
        file_put_contents($web.'/app/themes/sage/style.css', "/*\nTheme Name: Sage\nVersion: 10.1.0\n*/\n");
        // PHP-CLI, die vor jeder Ausgabe eine Warnung auf stdout schreibt.
        file_put_contents($this->root.'/bin/php', "#!/bin/sh\necho \"PHP Warning:  Module 'x' already loaded in Unknown on line 0\"\nexec '".PHP_BINARY."' \"\$@\"\n");
        chmod($this->root.'/bin/php', 0755);

        $result = $this->runScript(['--dry-run', '--php', $this->root.'/bin/php', '--wordpress', $web.'/wp']);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(PHP_VERSION, $payload['runtime']['php']['version']);
        $this->assertSame([['type' => 'theme', 'name' => 'sage', 'version' => '10.1.0']], $payload['packages']['wordpress']);
    }

    public function test_joomla_version_from_core_manifest_and_missing_directories(): void
    {
        mkdir($this->root.'/srv/j3/administrator/manifests/files', 0777, true);
        file_put_contents($this->root.'/srv/j3/administrator/manifests/files/joomla.xml', "<?xml version=\"1.0\"?>\n<extension type=\"file\">\n<version>3.10.12</version>\n</extension>\n");

        $payload = json_decode($this->runScript(['--dry-run', '--php', PHP_BINARY, '--joomla', $this->root.'/srv/j3'])['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['name' => 'joomla', 'version' => '3.10.12'], $payload['app']['framework']);
        $this->assertArrayNotHasKey('packages', $payload);

        $payload = json_decode($this->runScript(['--dry-run', '--php', PHP_BINARY, '--wordpress', $this->root.'/srv/fehlt'])['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['name' => 'wordpress'], $payload['app']['framework']);
        $this->assertSame([
            'app.framework: wp-includes/version.php not found',
            'packages.wordpress: wp-content not found',
        ], $payload['collect_errors']);
    }

    public function test_only_one_cms_option(): void
    {
        $result = $this->runScript(['--dry-run', '--wordpress', '/a', '--joomla', '/b']);

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('Nur eine Option', $result['stderr']);
    }

    public function test_python_runtime_and_packages(): void
    {
        $python = trim((string) shell_exec('command -v python3'));
        if ($python === '') {
            $this->markTestSkipped('python3 nötig');
        }
        // Zwei Fundstellen; foo.bar aus der zweiten wird nie geladen.
        foreach (['site1/Foo_Bar-1.2.0' => "Name: Foo_Bar\nVersion: 1.2.0\n", 'site1/requests-2.32.3' => "Name: requests\nVersion: 2.32.3\n", 'site2/foo.bar-9.9' => "Name: foo.bar\nVersion: 9.9\n"] as $dir => $meta) {
            mkdir($this->root.'/'.$dir.'.dist-info', 0777, true);
            file_put_contents($this->root.'/'.$dir.'.dist-info/METADATA', "Metadata-Version: 2.1\n".$meta);
        }
        // Ersatz-Python: ohne -I, damit PYTHONPATH die Fixtures findet.
        file_put_contents($this->root.'/bin/python', "#!/bin/sh\n[ \"\$1\" = -I ] && shift\nPYTHONPATH='{$this->root}/site1:{$this->root}/site2' exec '{$python}' \"\$@\"\n");
        chmod($this->root.'/bin/python', 0755);

        $result = $this->runScript(['--dry-run', '--python', $this->root.'/bin/python']);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertMatchesRegularExpression('/^3\.\d+\.\d+/', $payload['runtime']['python']['version']);
        $this->assertSame('CPython', $payload['runtime']['python']['implementation']);
        $pypi = array_column($payload['packages']['pypi'], 'version', 'name');
        $this->assertSame('1.2.0', $pypi['Foo_Bar']);
        $this->assertSame('2.32.3', $pypi['requests']);
        $this->assertArrayNotHasKey('foo.bar', $pypi, 'je Name nur die geladene Fundstelle');
        $this->assertArrayNotHasKey('composer', $payload['packages']);
        $this->assertContains('runtime', $payload['reporter']['capabilities']);
        $this->assertContains('packages', $payload['reporter']['capabilities']);
        $this->assertStringNotContainsString($this->root, $result['stdout'], 'keine Pfade im Payload');
    }

    public function test_missing_python_is_a_collect_error(): void
    {
        $payload = json_decode($this->runScript(['--dry-run', '--python', '/nonexistent/python'])['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['packages.pypi: python not found'], $payload['collect_errors']);
        $this->assertArrayNotHasKey('packages', $payload);
    }

    public function test_npm_packages_and_node_runtime(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node nötig');
        }
        // App 1: lockfileVersion 3
        mkdir($this->root.'/srv/next', 0777, true);
        file_put_contents($this->root.'/srv/next/package-lock.json', json_encode([
            'lockfileVersion' => 3,
            'packages' => [
                '' => ['name' => 'app', 'version' => '1.0.0'],
                'node_modules/next' => ['version' => '16.0.1', 'resolved' => 'https://secret.example/next.tgz'],
                'node_modules/@scope/pkg' => ['version' => '2.0.0'],
                'node_modules/a' => ['version' => '1.1.0'],
                'node_modules/a-b' => ['version' => '1.0.0'],
                'node_modules/a/node_modules/b' => ['version' => '10.0.0'],
                'node_modules/b' => ['version' => '9.0.0'],
                'node_modules/a/node_modules/@scope/pkg' => ['version' => '2.0.0'],
                'node_modules/eslint' => ['version' => '9.0.0', 'dev' => true],
                'node_modules/fsevents' => ['version' => '2.3.3', 'devOptional' => true],
                'node_modules/local' => ['resolved' => 'packages/local', 'link' => true],
                'node_modules/alias' => ['name' => 'real-pkg', 'version' => '3.0.0'],
                'node_modules/gitdep' => ['version' => 'git+https://example.test/x.git'],
                'packages/local' => ['version' => '0.0.1'],
            ],
        ]));
        // App 2: lockfileVersion 1 mit verschachtelten dependencies
        mkdir($this->root.'/srv/legacy', 0777, true);
        file_put_contents($this->root.'/srv/legacy/package-lock.json', json_encode([
            'lockfileVersion' => 1,
            'dependencies' => [
                'lodash' => ['version' => '4.17.21', 'dependencies' => ['nested' => ['version' => '1.0.0']]],
                'mocha' => ['version' => '10.0.0', 'dev' => true],
            ],
        ]));

        $result = $this->runScript([
            '--dry-run',
            '--node', $node,
            '--npm', $this->root.'/srv/next',
            '--npm', $this->root.'/srv/legacy',
            '--npm', $this->root.'/srv/fehlt',
        ]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $payload['runtime']['node']['version']);
        $this->assertSame([
            ['name' => '@scope/pkg', 'version' => '2.0.0'],
            ['name' => 'a', 'version' => '1.1.0'],
            ['name' => 'a-b', 'version' => '1.0.0'],
            ['name' => 'b', 'version' => '10.0.0'],
            ['name' => 'b', 'version' => '9.0.0'],
            ['name' => 'lodash', 'version' => '4.17.21'],
            ['name' => 'nested', 'version' => '1.0.0'],
            ['name' => 'next', 'version' => '16.0.1'],
            ['name' => 'real-pkg', 'version' => '3.0.0'],
        ], $payload['packages']['npm']);
        $this->assertSame(['packages.npm[3]: no package-lock.json'], $payload['collect_errors']);
        $this->assertContains('runtime', $payload['reporter']['capabilities']);
        $this->assertContains('packages', $payload['reporter']['capabilities']);
        $this->assertStringNotContainsString($this->root, $result['stdout'], 'keine Pfade im Payload');
        $this->assertStringNotContainsString('secret.example', $result['stdout']);
    }

    public function test_missing_node_is_a_collect_error(): void
    {
        mkdir($this->root.'/srv/app', 0777, true);
        $result = $this->runScript(['--dry-run', '--node', '/nonexistent/node', '--npm', $this->root.'/srv/app']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['packages.npm: node not found'], $payload['collect_errors']);
        $this->assertArrayNotHasKey('packages', $payload);
    }

    public function test_container_mode_reports_image_without_host_values(): void
    {
        $result = $this->runScript([
            '--dry-run', '--container',
            '--hostname', 'webgpt', '--environment', 'production',
            '--app-name', 'TUM webGPT', '--app-version', 'abc1234',
        ], ['TUM_SYSTEM_REPORT_APT_GET' => '/nonexistent/apt-get']);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('ubuntu', $payload['os']['id']);
        foreach (['patch', 'kernel', 'uptime_s'] as $key) {
            $this->assertArrayNotHasKey($key, $payload['os'], "{$key} gehört dem Host, nicht dem Image");
        }
        $this->assertArrayNotHasKey('collect_errors', $payload, 'apt-get wird gar nicht erst aufgerufen');
        $this->assertSame(['os', 'container'], $payload['reporter']['capabilities']);
        $this->assertSame(['hostname' => 'webgpt', 'environment' => 'production'], $payload['instance']);
        $this->assertSame(['name' => 'TUM webGPT', 'version' => 'abc1234'], $payload['app']);
    }

    public function test_send_payload_rejects_non_json(): void
    {
        file_put_contents($this->root.'/payload.json', 'kein json');
        $result = $this->runScript(['--send-payload', $this->root.'/payload.json'], ['TUM_SYSTEM_REPORT_TOKEN' => 'itps_x']);
        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('kein JSON-Objekt', $result['stderr']);

        $result = $this->runScript(['--send-payload', $this->root.'/fehlt.json'], ['TUM_SYSTEM_REPORT_TOKEN' => 'itps_x']);
        $this->assertSame(2, $result['exit']);
    }

    public function test_refuses_missing_token_and_plain_http(): void
    {
        $result = $this->runScript([], ['TUM_SYSTEM_REPORT_TOKEN' => '']);
        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('Kein Token', $result['stderr']);

        $result = $this->runScript([], ['TUM_SYSTEM_REPORT_TOKEN' => 'itps_x', 'TUM_SYSTEM_REPORT_URL' => 'http://portal.example.org/report']);
        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('https', $result['stderr']);
    }

    public function test_pushes_with_token_from_config_and_checks_response(): void
    {
        if (! is_executable('/usr/bin/curl') && ! is_executable('/opt/homebrew/bin/curl')) {
            $this->markTestSkipped('curl nötig');
        }
        $port = random_int(20000, 40000);
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, dirname(__DIR__).'/fixtures/script-server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['SR_CAPTURE_DIR' => $this->root],
        );
        $this->assertIsResource($server);
        try {
            for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
                usleep(100_000);
            }

            file_put_contents($this->root.'/etc/tum-system-report.conf', "# Kommentar\nTOKEN=\"itps_good\"\nURL=http://127.0.0.1:{$port}/interface/systems/report\n");
            $result = $this->runScript(['--config', $this->root.'/etc/tum-system-report.conf']);
            $this->assertSame(0, $result['exit'], $result['stderr']);
            $this->assertStringContainsString('neuer Stand', $result['stdout']);

            $request = json_decode((string) file_get_contents($this->root.'/request.json'), true);
            $this->assertSame('POST', $request['method']);
            $this->assertSame('Bearer itps_good', $request['authorization']);
            $this->assertSame('application/json', $request['content_type']);
            $this->assertSame('tum.system-report/v2', json_decode($request['body'], true)['schema']);

            // Vorher erzeugter Payload (z. B. aus einem Image ohne curl) geht unverändert raus.
            $dry = $this->runScript(['--dry-run', '--container', '--hostname', 'img'])['stdout'];
            file_put_contents($this->root.'/payload.json', $dry);
            $result = $this->runScript(['--send-payload', $this->root.'/payload.json', '--config', $this->root.'/etc/tum-system-report.conf']);
            $this->assertSame(0, $result['exit'], $result['stderr']);
            $request = json_decode((string) file_get_contents($this->root.'/request.json'), true);
            $this->assertSame(trim($dry), $request['body']);
            $this->assertSame('Bearer itps_good', $request['authorization']);

            // Falsches Token: Exit 1 mit HTTP-Status
            $result = $this->runScript([], ['TUM_SYSTEM_REPORT_TOKEN' => 'itps_bad', 'TUM_SYSTEM_REPORT_URL' => "http://127.0.0.1:{$port}/x"]);
            $this->assertSame(1, $result['exit']);
            $this->assertStringContainsString('HTTP 401', $result['stderr']);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
