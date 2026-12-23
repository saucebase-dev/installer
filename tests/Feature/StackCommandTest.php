<?php

namespace Saucebase\Installer\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Saucebase\Installer\Console\Commands\StackCommand;
use Saucebase\Installer\Tests\TestCase;

class StackCommandTest extends TestCase
{
    private const APP_CSS = "@import 'tailwindcss';\n@source '../../vendor/saucebase/core/stubs/stack/*/js';\n@source '../../modules/*/resources/js';\n";

    private Filesystem $files;

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests are about git really tracking files, in a temporary repository.
        $this->allowRealProcess("'git' *");

        $this->files = new Filesystem;
        $this->tmpDir = sys_get_temp_dir().'/saucebase-fw-test-'.uniqid();
        $this->files->makeDirectory($this->tmpDir.'/resources/js', 0755, true);
        $this->files->makeDirectory($this->tmpDir.'/resources/views', 0755, true);
        $this->files->ensureDirectoryExists($this->tmpDir.'/vendor/saucebase/core');

        // Seed initial tracked files so git checkout works in reset tests
        file_put_contents($this->tmpDir.'/saucebase.json', json_encode(['framework' => null]).PHP_EOL);
        file_put_contents($this->tmpDir.'/package.json', '{}');
        file_put_contents($this->tmpDir.'/vite.config.js', '// vite');
        file_put_contents($this->tmpDir.'/tsconfig.json', '{}');
        file_put_contents($this->tmpDir.'/eslint.config.js', '// eslint');
        file_put_contents($this->tmpDir.'/components.json', '{}');
        file_put_contents($this->tmpDir.'/resources/views/app.blade.php', '<!-- blade -->');

        // Init a real git repo so git update-index and git checkout work
        exec("git -C {$this->tmpDir} init -q 2>/dev/null");
        exec("git -C {$this->tmpDir} config user.email 'test@test.com' 2>/dev/null");
        exec("git -C {$this->tmpDir} config user.name 'Test' 2>/dev/null");
        exec("git -C {$this->tmpDir} add -A 2>/dev/null");
        exec("git -C {$this->tmpDir} commit -q -m 'initial' 2>/dev/null");

        $tmpDir = $this->tmpDir;
        $this->bindCommand(new class(new Filesystem, $tmpDir, $tmpDir.'/resources/js') extends StackCommand
        {
            protected function runNpmInstall(): void {}
        });
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->tmpDir);
        $this->files->deleteDirectory($this->tmpDir.'-core');
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Validation
    // -------------------------------------------------------------------------

    public function test_rejects_invalid_framework(): void
    {
        $this->artisan('stack svelte')
            ->assertFailed()
            ->expectsOutputToContain('Invalid framework');
    }

    // -------------------------------------------------------------------------
    // Dev mode
    // -------------------------------------------------------------------------

    public function test_dev_mode_writes_saucebase_json(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $data = json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true);
        $this->assertSame('vue', $data['framework']);
        $this->assertTrue($data['contributor']);
        $this->assertSame(['framework', 'contributor'], array_keys($data));
    }

    public function test_the_stack_name_is_case_insensitive(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack Vue --dev')->assertSuccessful();

        $this->assertSame('vue', json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true)['framework']);
    }

    public function test_selecting_a_stack_keeps_the_other_settings(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeSourceDir('vue');
        file_put_contents($this->tmpDir.'/saucebase.json', json_encode(['framework' => null, 'ssr' => false]));

        $this->artisan('stack vue --dev --no-skip-worktree')->assertSuccessful();

        $this->assertSame(
            ['framework' => 'vue', 'ssr' => false, 'contributor' => true],
            json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true),
        );
    }

    public function test_dev_mode_writes_only_the_app_shim(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertStringContainsString("import '../../vendor/saucebase/core/stubs/stack/vue/js/app'", file_get_contents($this->tmpDir.'/resources/js/app.ts'));
        // The Inertia Vite plugin renders on the server from app.ts: there is no ssr entry.
        $this->assertFileDoesNotExist($this->tmpDir.'/resources/js/ssr.ts');
    }

    public function test_dev_mode_react_writes_tsx_entry_points(): void
    {
        $this->seedFakeStubs('react');

        $this->artisan('stack react --dev')->assertSuccessful();

        $this->assertStringContainsString("import '../../vendor/saucebase/core/stubs/stack/react/js/app'", file_get_contents($this->tmpDir.'/resources/js/app.tsx'));
        $this->assertFileDoesNotExist($this->tmpDir.'/resources/js/ssr.tsx');
    }

    public function test_dev_mode_runs_npm_install(): void
    {
        $this->seedFakeStubs('vue');
        $spy = (object) ['called' => false];

        $tmpDir = $this->tmpDir;
        $this->bindCommand(new class(new Filesystem, $tmpDir, $tmpDir.'/resources/js', $spy) extends StackCommand
        {
            private object $spy;

            public function __construct(Filesystem $files, string $basePath, string $jsRoot, object $spy)
            {
                parent::__construct($files, $basePath, $jsRoot);
                $this->spy = $spy;
            }

            protected function runNpmInstall(): void
            {
                $this->spy->called = true;
            }
        });

        $this->artisan('stack vue --dev')->assertSuccessful();
        $this->assertTrue($spy->called);
    }

    public function test_dev_mode_does_not_copy_source_files(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeSourceDir('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmpDir.'/resources/js/pages/Index.vue');
    }

    public function test_dev_mode_copies_config_files_to_root(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertFileExists($this->tmpDir.'/vite.config.js');
        $this->assertFileExists($this->tmpDir.'/tsconfig.json');
        $this->assertFileExists($this->tmpDir.'/package.json');
        $this->assertFileExists($this->tmpDir.'/eslint.config.js');
        $this->assertFileExists($this->tmpDir.'/components.json');
    }

    public function test_dev_mode_copies_package_lock_to_root(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertFileExists($this->tmpDir.'/package-lock.json');
    }

    public function test_dev_mode_copies_view_files_from_stubs(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeViewStub('vue', 'app.ts');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $blade = file_get_contents($this->tmpDir.'/resources/views/app.blade.php');
        $this->assertStringContainsString('app.ts', $blade);
    }

    public function test_dev_mode_does_not_rewrite_paths_in_config_files(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $tsconfig = file_get_contents($this->tmpDir.'/tsconfig.json');
        $this->assertStringContainsString('vendor/saucebase/core/stubs/stack/vue/js/*', $tsconfig);
    }

    public function test_dev_mode_writes_no_module_entry_point(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeModule('testmodule', 'vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        // Core finds a module's setup in resources/js/vue/app.ts itself, so module
        // repos carry no shim for the command to rewrite on every stack switch.
        $this->assertFileDoesNotExist($this->tmpDir.'/modules/testmodule/resources/js/app.ts');
    }

    public function test_dev_mode_skips_module_without_framework_dir(): void
    {
        $this->seedFakeStubs('vue');
        // module exists but only has react/, not vue/
        $this->seedFakeModule('reactonly', 'react');

        $this->artisan('stack vue --dev')
            ->assertSuccessful();

        // app.ts should NOT be written for a module missing the target framework dir
        $this->assertFileDoesNotExist($this->tmpDir.'/modules/reactonly/resources/js/app.ts');
    }

    // -------------------------------------------------------------------------
    // Dev mode guard
    // -------------------------------------------------------------------------

    public function test_dev_mode_guards_against_running_twice(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->artisan('stack react --dev')
            ->assertFailed()
            ->expectsOutputToContain('already set to "vue"');
    }

    public function test_dev_mode_same_framework_twice_also_fails(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->artisan('stack vue --dev')
            ->assertFailed()
            ->expectsOutputToContain('already set to "vue"');
    }

    // -------------------------------------------------------------------------
    // --no-skip-worktree
    // -------------------------------------------------------------------------

    public function test_no_skip_worktree_option_is_accepted(): void
    {
        $this->seedFakeStubs('vue');

        // should succeed without errors even with the flag
        $this->artisan('stack vue --dev --no-skip-worktree')
            ->assertSuccessful();

        $data = json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true);
        $this->assertSame('vue', $data['framework']);
    }

    // -------------------------------------------------------------------------
    // --no-install
    // -------------------------------------------------------------------------

    public function test_dev_mode_runs_npm_install_by_default(): void
    {
        $this->seedFakeStubs('vue');
        $spy = $this->bindNpmSpy();

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertSame(1, $spy->npmCalls);
    }

    public function test_no_install_option_skips_npm_install(): void
    {
        $this->seedFakeStubs('vue');
        $spy = $this->bindNpmSpy();

        $this->artisan('stack vue --dev --no-install')->assertSuccessful();

        $this->assertSame(0, $spy->npmCalls);
    }

    /** Bind a StackCommand that counts runNpmInstall() calls instead of shelling out. */
    // -------------------------------------------------------------------------
    // Contributor checkout: core symlinked
    // -------------------------------------------------------------------------

    /** Storybook's docgen and editors find core's components by their real path: they need a tsconfig there. */
    public function test_dev_mode_gives_a_symlinked_core_a_tsconfig_that_extends_the_app(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $app = realpath($this->tmpDir);
        $config = json_decode(file_get_contents($core.'/stubs/stack/vue/js/tsconfig.json'), true);
        $this->assertSame($app.'/tsconfig.json', $config['extends']);
        $this->assertSame([$app.'/vendor/saucebase/core/stubs/stack/vue/js/*'], $config['compilerOptions']['paths']['@/*']);
        $this->assertSame(['**/*.ts', '**/*.vue'], $config['include']);
    }

    /**
     * Packages resolve from core's real path through a link to the app's node_modules, as
     * from inside the app: a `*` path mapping would skip packages' `exports`
     * (`storybook/test`) and never reach type references (`vite/client`).
     */
    public function test_dev_mode_links_a_symlinked_core_to_the_app_packages(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $link = $core.'/stubs/stack/vue/js/node_modules';
        $this->assertTrue(is_link($link));
        $this->assertSame(realpath($this->tmpDir).'/node_modules', readlink($link));
        $config = json_decode(file_get_contents($core.'/stubs/stack/vue/js/tsconfig.json'), true);
        $this->assertArrayNotHasKey('*', $config['compilerOptions']['paths']);
    }

    /** Another workspace on the same core (a template's app) ran it last: follow this app. */
    public function test_dev_mode_repoints_a_package_link_left_by_another_workspace(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('vue');
        $this->files->ensureDirectoryExists($core.'/stubs/stack/vue/js');
        symlink($this->tmpDir.'-elsewhere/node_modules', $core.'/stubs/stack/vue/js/node_modules');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertSame(realpath($this->tmpDir).'/node_modules', readlink($core.'/stubs/stack/vue/js/node_modules'));
    }

    public function test_dev_mode_react_includes_tsx_in_the_core_tsconfig(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('react');

        $this->artisan('stack react --dev')->assertSuccessful();

        $config = json_decode(file_get_contents($core.'/stubs/stack/react/js/tsconfig.json'), true);
        $this->assertSame(['**/*.ts', '**/*.tsx'], $config['include']);
    }

    /** Core from Packagist sits inside the app, where the app's tsconfig already reaches. */
    public function test_dev_mode_leaves_a_core_inside_vendor_alone(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmpDir.'/vendor/saucebase/core/stubs/stack/vue/js/tsconfig.json');
    }

    public function test_reset_removes_the_core_tsconfig(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->artisan('stack --reset')->assertSuccessful();

        $this->assertFileDoesNotExist($core.'/stubs/stack/vue/js/tsconfig.json');
        $this->assertFalse(is_link($core.'/stubs/stack/vue/js/node_modules'));
    }

    /** Another workspace on the same core ran `--dev` since: the shared config is now its own. */
    public function test_reset_keeps_the_core_config_of_another_workspace(): void
    {
        $core = $this->linkCore();
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();

        $tsconfig = $core.'/stubs/stack/vue/js/tsconfig.json';
        $link = $core.'/stubs/stack/vue/js/node_modules';
        $theirs = json_encode(['extends' => $this->tmpDir.'-elsewhere/tsconfig.json']);
        file_put_contents($tsconfig, $theirs);
        unlink($link);
        symlink($this->tmpDir.'-elsewhere/node_modules', $link);

        $this->artisan('stack --reset')->assertSuccessful();

        $this->assertStringEqualsFile($tsconfig, $theirs);
        $this->assertSame($this->tmpDir.'-elsewhere/node_modules', readlink($link));
    }

    private function bindNpmSpy(): StackCommand
    {
        $tmpDir = $this->tmpDir;
        $spy = new class(new Filesystem, $tmpDir, $tmpDir.'/resources/js') extends StackCommand
        {
            public int $npmCalls = 0;

            protected function runNpmInstall(): void
            {
                $this->npmCalls++;
            }
        };
        $this->bindCommand($spy);

        return $spy;
    }

    // -------------------------------------------------------------------------
    // Warnings
    // -------------------------------------------------------------------------

    public function test_dev_mode_leaves_untracked_entry_points_alone_without_a_warning(): void
    {
        $this->seedFakeStubs('react');

        // app.tsx is generated and gitignored, not tracked: there is nothing to hide from git.
        $this->artisan('stack react --dev')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('Could not skip-worktree');
    }

    public function test_dev_mode_leaves_module_files_out_of_skip_worktree(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeModule('testmodule', 'vue');

        $this->artisan('stack vue --dev')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('modules/testmodule');
    }

    public function test_dev_mode_no_warnings_for_tracked_config_files(): void
    {
        $this->seedFakeStubs('vue');

        // config files are committed in setUp — should not warn
        $this->artisan('stack vue --dev')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('Could not skip-worktree package.json')
            ->doesntExpectOutputToContain('Could not skip-worktree vite.config.js')
            ->doesntExpectOutputToContain('Could not skip-worktree saucebase.json');
    }

    public function test_reset_warns_when_file_cannot_be_restored(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();

        // Manually delete the entry point before reset so git checkout fails AND file is gone
        unlink($this->tmpDir.'/resources/js/app.ts');

        $this->artisan('stack --reset')
            ->assertSuccessful()
            ->expectsOutputToContain('Could not restore resources/js/app.ts');
    }

    public function test_no_skip_worktree_suppresses_all_warnings(): void
    {
        $this->seedFakeStubs('react');

        $this->artisan('stack react --dev --no-skip-worktree')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('Could not skip-worktree');
    }

    // -------------------------------------------------------------------------
    // Applications
    // -------------------------------------------------------------------------

    public function test_it_refuses_a_folder_without_saucebase(): void
    {
        $elsewhere = sys_get_temp_dir().'/saucebase-fw-elsewhere-'.uniqid();
        $this->files->makeDirectory($elsewhere);

        $this->artisan('stack vue --dev --path='.$elsewhere)
            ->assertFailed()
            ->expectsOutputToContain('has no vendor/saucebase/core');

        // Nothing was written there.
        $this->assertSame([], $this->files->allFiles($elsewhere, true));

        $this->files->deleteDirectory($elsewhere);
    }

    public function test_it_sends_an_application_to_the_core_install(): void
    {
        $this->artisan('stack vue')
            ->assertFailed()
            ->expectsOutputToContain('php artisan saucebase:install');
    }

    // -------------------------------------------------------------------------
    // Reset
    // -------------------------------------------------------------------------

    public function test_reset_does_nothing_when_no_framework_selected(): void
    {
        $this->files->delete($this->tmpDir.'/saucebase.json');

        $this->artisan('stack --reset')
            ->assertSuccessful()
            ->expectsOutputToContain('nothing to reset');
    }

    public function test_reset_restores_config_files_via_git_checkout(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();

        // config files were overwritten with stub content
        $this->assertStringContainsString('vue', file_get_contents($this->tmpDir.'/vite.config.js'));

        $this->artisan('stack --reset')->assertSuccessful();

        // git checkout restored originals
        $this->assertEquals('// vite', file_get_contents($this->tmpDir.'/vite.config.js'));
        $data = json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true);
        $this->assertNull($data['framework']);
    }

    public function test_reset_deletes_generated_entry_points(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertFileExists($this->tmpDir.'/resources/js/app.ts');

        $this->artisan('stack --reset')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmpDir.'/resources/js/app.ts');
    }

    public function test_reset_preserves_module_entry_points(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeModule('testmodule', 'vue');

        // A flattened (installed) module keeps its real entry at the root.
        file_put_contents($this->tmpDir.'/modules/testmodule/resources/js/app.ts', '// module');

        $this->artisan('stack vue --dev')->assertSuccessful();
        $this->artisan('stack --reset')->assertSuccessful();

        // Module app.ts is tracked in the module's own repo — neither command touches it.
        $this->assertSame('// module', file_get_contents($this->tmpDir.'/modules/testmodule/resources/js/app.ts'));
    }

    public function test_reset_deletes_package_lock(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();
        $this->assertFileExists($this->tmpDir.'/package-lock.json');

        $this->artisan('stack --reset')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmpDir.'/package-lock.json');
    }

    public function test_reset_allows_selecting_framework_again(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();
        $this->artisan('stack --reset')->assertSuccessful();

        $this->seedFakeStubs('react');
        $this->artisan('stack react --dev')->assertSuccessful();

        $data = json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true);
        $this->assertSame('react', $data['framework']);
    }

    // -------------------------------------------------------------------------
    // CSS
    // -------------------------------------------------------------------------

    public function test_dev_mode_copies_the_css_from_core(): void
    {
        $this->seedFakeStubs('vue');

        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->assertSame(self::APP_CSS, file_get_contents($this->tmpDir.'/resources/css/app.css'));
        $this->assertFileExists($this->tmpDir.'/resources/css/filament/admin/theme.css');
    }

    public function test_reset_refuses_to_leave_css_edits_behind(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();
        file_put_contents($this->tmpDir.'/resources/css/app.css', '/* edited */');

        $this->artisan('stack --reset')
            ->assertFailed()
            ->expectsOutputToContain('saucebase stack --sync');

        $this->assertSame('vue', json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true)['framework']);
    }

    public function test_reset_goes_ahead_when_the_css_is_untouched_or_forced(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();
        $this->artisan('stack --reset')->assertSuccessful();

        $this->artisan('stack vue --dev')->assertSuccessful();
        file_put_contents($this->tmpDir.'/resources/css/app.css', '/* edited */');
        $this->artisan('stack --reset --force')->assertSuccessful();
    }

    public function test_sync_copies_css_edits_back_to_core(): void
    {
        $this->seedFakeStubs('vue');
        $this->artisan('stack vue --dev')->assertSuccessful();
        file_put_contents($this->tmpDir.'/resources/css/app.css', '/* edited */');
        unlink($this->tmpDir.'/resources/css/filament/admin/theme.css');

        $this->artisan('stack --sync')->assertSuccessful();

        $core = $this->tmpDir.'/vendor/saucebase/core/stubs/stack/css';
        $this->assertSame('/* edited */', file_get_contents($core.'/app.css'));
        $this->assertFileDoesNotExist($core.'/filament/admin/theme.css');
        $this->artisan('stack --reset')->assertSuccessful();
    }

    public function test_sync_needs_a_contributor_checkout(): void
    {
        $this->artisan('stack --sync')
            ->assertFailed()
            ->expectsOutputToContain('contributor');
    }

    // -------------------------------------------------------------------------
    // Template workspace ("template" in saucebase.json)
    // -------------------------------------------------------------------------

    /** The workspace builds a template: switching stacks must not forget which. */
    public function test_reset_keeps_the_template_the_workspace_builds(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeTemplate();
        $this->artisan('stack vue --dev')->assertSuccessful();

        $this->artisan('stack --reset')->assertSuccessful();

        $data = json_decode(file_get_contents($this->tmpDir.'/saucebase.json'), true);
        $this->assertNull($data['framework']);
        $this->assertSame('uptime', $data['template']);
    }

    /**
     * The template's own files (CSS, page shell, tsconfig) are core's business: the stack
     * command only points at the core command that puts them back for the stack chosen.
     */
    public function test_a_template_workspace_is_told_to_restore_its_stubs(): void
    {
        $this->seedFakeStubs('react');
        $this->seedFakeTemplate();

        $this->artisan('stack react --dev')
            ->assertSuccessful()
            ->expectsOutputToContain('php artisan saucebase:template-capture --restore');
    }

    /** A template's CSS belongs in its stubs, never in core: --sync is the wrong way out. */
    public function test_a_template_workspace_with_css_changes_is_sent_to_capture_not_sync(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeTemplate();
        $this->artisan('stack vue --dev')->assertSuccessful();
        file_put_contents($this->tmpDir.'/resources/css/app.css', '/* the template\'s */');

        $this->artisan('stack --reset')
            ->assertFailed()
            ->expectsOutputToContain('php artisan saucebase:template-capture')
            ->doesntExpectOutputToContain('--sync');
    }

    /** Run from elsewhere with --path: the commands it names run in that workspace, not here. */
    public function test_a_template_workspace_named_by_path_is_told_to_go_there_first(): void
    {
        $this->seedFakeStubs('vue');
        $this->seedFakeTemplate();

        $this->artisan('stack vue --dev --path='.$this->tmpDir)
            ->assertSuccessful()
            ->expectsOutputToContain("cd '{$this->tmpDir}' && php artisan saucebase:template-capture --restore");

        file_put_contents($this->tmpDir.'/resources/css/app.css', '/* the template\'s */');

        $this->artisan('stack --reset --path='.$this->tmpDir)
            ->assertFailed()
            ->expectsOutputToContain("cd '{$this->tmpDir}' && php artisan saucebase:template-capture")
            ->expectsOutputToContain("cd '{$this->tmpDir}' && saucebase stack --reset --force");
    }

    public function test_a_plain_checkout_is_not_told_to_restore_stubs(): void
    {
        $this->seedFakeStubs('react');

        $this->artisan('stack react --dev')
            ->assertSuccessful()
            ->doesntExpectOutputToContain('template-capture');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Core as a contributor has it: a clone outside the app, linked into vendor/. */
    private function linkCore(): string
    {
        $core = $this->tmpDir.'-core';
        $this->files->makeDirectory($core, 0755, true);
        $this->files->deleteDirectory($this->tmpDir.'/vendor/saucebase/core');
        symlink($core, $this->tmpDir.'/vendor/saucebase/core');

        return $core;
    }

    private function seedFakeTemplate(): void
    {
        file_put_contents($this->tmpDir.'/saucebase.json', json_encode(['framework' => null, 'template' => 'uptime']).PHP_EOL);
    }

    private function seedFakeViewStub(string $framework, string $entry): void
    {
        $viewDir = $this->tmpDir."/vendor/saucebase/core/stubs/stack/{$framework}/views";
        $this->files->ensureDirectoryExists($viewDir);
        file_put_contents($viewDir.'/app.blade.php', "@vite(['{$entry}'])");
    }

    private function seedFakeStubs(string $framework): void
    {
        $stubDir = $this->tmpDir."/vendor/saucebase/core/stubs/stack/{$framework}/config";
        $this->files->ensureDirectoryExists($stubDir);

        file_put_contents($stubDir.'/vite.config.js', "import { saucebase } from './vendor/saucebase/core/resources/js/{$framework}/vite.ts';");
        file_put_contents($stubDir.'/tsconfig.json', "{\"compilerOptions\": {\"paths\": {\"@/*\": [\"./vendor/saucebase/core/stubs/stack/{$framework}/js/*\"]}}, \"include\": [\"resources/js/*.ts\"]}");
        file_put_contents($stubDir.'/package.json', '{}');
        file_put_contents($stubDir.'/package-lock.json', '{}');
        file_put_contents($stubDir.'/eslint.config.js', '// eslint');
        file_put_contents($stubDir.'/components.json', '{}');
        $this->seedFakeViewStub($framework, $framework === 'react' ? 'app.tsx' : 'app.ts');

        $cssDir = $this->tmpDir.'/vendor/saucebase/core/stubs/stack/css';
        $this->files->ensureDirectoryExists($cssDir.'/filament/admin');
        file_put_contents($cssDir.'/app.css', self::APP_CSS);
        file_put_contents($cssDir.'/filament/admin/theme.css', '/* filament */');
    }

    private function seedFakeSourceDir(string $framework): void
    {
        $jsRoot = $this->tmpDir."/vendor/saucebase/core/stubs/stack/{$framework}/js";
        $this->files->ensureDirectoryExists($jsRoot.'/pages');

        $ext = $framework === 'react' ? 'tsx' : 'vue';
        file_put_contents($jsRoot."/pages/Index.{$ext}", '<!-- fake -->');
    }

    private function seedFakeModule(string $name, string $framework): void
    {
        $fwDir = $this->tmpDir."/modules/{$name}/resources/js/{$framework}";
        $this->files->ensureDirectoryExists($fwDir);
        file_put_contents($fwDir.'/app.'.($framework === 'react' ? 'tsx' : 'ts'), "export default {};\n");
    }
}
