<?php

namespace MicroweberPackages\SharedServerScripts;

use MicroweberPackages\SharedServerScripts\FileManager\Adapters\NativeFileManager;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\NativeShellExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the shared-tree corruption that occurs when a
 * per-child symlink reinstall runs against an install provisioned with a
 * WHOLE-DIRECTORY symlink layout (e.g. install/Modules -> shared/Modules).
 *
 * Without the ensureRealTargetParent() guard, a per-child target like
 * install/Modules/<Name> resolves THROUGH the parent symlink into the shared
 * source, so removeFileOrFolder() + symlink() delete real shared files and
 * create self-referential loops (shared/Modules/<Name> -> shared/Modules/<Name>),
 * breaking every site that reads from the shared tree.
 */
class MicroweberReinstallerSymlinkParentGuardTest extends TestCase
{
    private $base;
    private $source;
    private $install;

    protected function setUp(): void
    {
        $this->base = dirname(__DIR__) . '/temp/symlink-parent-guard-' . getmypid();
        $this->source = $this->base . '/shared';
        $this->install = $this->base . '/site';

        $this->rrmdir($this->base);

        // Minimal v3 source tree (isMicroweberV3() keys on /Templates).
        $this->mk($this->source . '/Templates/Bootstrap');
        $this->mk($this->source . '/Modules/Backup/functions');
        file_put_contents($this->source . '/Modules/Backup/functions/helpers.php', "<?php // shared helper\n");
        $this->mk($this->source . '/Modules/Shop');
        $this->mk($this->source . '/ExtraModules/LoginWithToken');
        $this->mk($this->source . '/config');
        file_put_contents($this->source . '/config/app.php', "<?php return [];\n");
        $this->mk($this->source . '/vendor');
        $this->mk($this->source . '/src');
        $this->mk($this->source . '/resources');
        $this->mk($this->source . '/routes');
        $this->mk($this->source . '/app');
        $this->mk($this->source . '/packages');
        $this->mk($this->source . '/database/migrations');
        $this->mk($this->source . '/database/seeds');
        $this->mk($this->source . '/database/factories');
        $this->mk($this->source . '/public/build');
        $this->mk($this->source . '/storage');
        file_put_contents($this->source . '/storage/branding_saas.json', "{}\n");
        file_put_contents($this->source . '/version.txt', "3.0\n");

        // Install provisioned with WHOLE-DIRECTORY symlinks into the shared
        // tree — this is the hazardous layout.
        $this->mk($this->install);
        $this->mk($this->install . '/config');
        foreach (['Modules', 'Templates', 'ExtraModules', 'vendor', 'src', 'resources', 'routes', 'app', 'packages', 'database', 'public', 'storage'] as $whole) {
            symlink($this->source . '/' . $whole, $this->install . '/' . $whole);
        }
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->base);
    }

    public function testReinstallDoesNotCorruptSharedTreeFromWholeDirSymlinkLayout()
    {
        $reinstaller = new class extends MicroweberReinstaller {
            // Neutralize ownership changes in the unit environment.
            public function _chownFolders() {}
        };
        $reinstaller->setPath($this->install);
        $reinstaller->setSourcePath($this->source);
        $reinstaller->setFileManager(new NativeFileManager());
        $reinstaller->setShellExecutor(new NativeShellExecutor());

        $reinstaller->runSymlinkReinstall();

        // 1. The shared source must be intact — NOT a self-referential loop.
        $this->assertDirectoryExists($this->source . '/Modules/Backup', 'shared Modules/Backup must survive');
        $this->assertFileExists($this->source . '/Modules/Backup/functions/helpers.php', 'shared core helper must survive');
        $this->assertFalse(
            is_link($this->source . '/Modules/Backup'),
            'shared Modules/Backup must not have been turned into a symlink (self-loop)'
        );

        // 2. The install parent must be a REAL directory now (not the old whole-dir symlink).
        $this->assertDirectoryExists($this->install . '/Modules');
        $this->assertFalse(is_link($this->install . '/Modules'), 'install/Modules must be materialized as a real dir');

        // 3. Every shared child is linked into the install.
        $this->assertTrue(is_link($this->install . '/Modules/Backup'), 'install child symlink must exist');
        $this->assertTrue(is_link($this->install . '/Modules/Shop'), 'all children enumerated, none dropped');
        $this->assertSame(
            realpath($this->source . '/Modules/Backup'),
            realpath($this->install . '/Modules/Backup'),
            'install child must resolve to the shared source, not itself'
        );
        $this->assertFileExists($this->install . '/Modules/Backup/functions/helpers.php', 'core helper reachable through the install');

        // 4. ExtraModules is symlinked whole-dir (parent is the real install root), still intact.
        $this->assertTrue(is_link($this->install . '/ExtraModules'));
        $this->assertDirectoryExists($this->source . '/ExtraModules/LoginWithToken', 'shared ExtraModules child survives');

        // 5. No broken/self-loop symlinks anywhere in the shared tree.
        $this->assertSame(0, $this->countSelfLoops($this->source), 'no self-referential symlinks in shared tree');
    }

    private function countSelfLoops($dir)
    {
        $count = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $path => $info) {
            if (is_link($path) && !file_exists($path)) {
                $count++;
            }
        }
        return $count;
    }

    private function mk($dir)
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    private function rrmdir($dir)
    {
        if (!file_exists($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir)) {
            unlink($dir);
            return;
        }
        if (is_file($dir)) {
            unlink($dir);
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->rrmdir($dir . '/' . $item);
        }
        rmdir($dir);
    }
}
