<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * The installer in an application that installed only the file driver.
 */
class InstallCommandTest extends TestCase
{
    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_choosing_files_makes_the_log_directories_and_nothing_else(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--http' => true, '--activity' => true, '--http-driver' => 'file', '--no-interaction' => true])
            ->expectsOutputToContain("HTTP logs directory [{$this->directory}/logs/http] is writable.")
            ->doesntExpectOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $env = Dotenv::parse((string) file_get_contents($this->directory.'/.env'));
        $this->assertSame('file', $env['HTTP_LOGS_DRIVER']);
        $this->assertSame('file', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertFileExists(config_path('audit_file.php'));
        $this->assertDirectoryExists($this->directory.'/logs/http');
        $this->assertDirectoryExists($this->directory.'/logs/activity');
        $this->assertDirectoryDoesNotExist(database_path('migrations'));
    }

    public function test_only_the_chosen_feature_gets_a_directory(): void
    {
        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertDirectoryExists($this->directory.'/logs/activity');
        $this->assertDirectoryDoesNotExist($this->directory.'/logs/http');
    }

    public function test_the_performance_flags_use_the_files_without_fetching_anything(): void
    {
        $this->skipWithoutEnvWriter();
        config(['audit_file.permissions.directory' => 0750]);

        $this->artisan('elastic-audit:install', ['--metrics' => true, '--profiles' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $env = Dotenv::parse((string) file_get_contents($this->directory.'/.env'));
        $this->assertSame('file', $env['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertSame([], $this->app->make(ComposerRequire::class)->runs);

        foreach (['metrics', 'profiles'] as $directory) {
            $this->assertDirectoryExists($this->directory.'/logs/'.$directory);

            // Windows reports the same mode for every directory.
            if (PHP_OS_FAMILY !== 'Windows') {
                $this->assertSame(0750, fileperms($this->directory.'/logs/'.$directory) & 0777);
            }
        }

        $this->assertDirectoryDoesNotExist($this->directory.'/logs/http');
        $this->assertDirectoryDoesNotExist($this->directory.'/logs/activity');
    }

    public function test_a_directory_that_cannot_be_made_exits_with_one(): void
    {
        touch($this->directory.'/logs');

        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-interaction' => true])
            ->expectsOutputToContain("{$this->directory}/logs/activity")
            ->assertExitCode(1);
    }

    public function test_prune_command_deletes_from_the_files(): void
    {
        config(['activity_logs.driver' => 'file']);
        $this->app->make(ActivityLogStore::class)->write(LogDataFactory::activity(['timestamp' => '2020-01-01T00:00:00.000Z', 'retentionDays' => 1]));

        $this->artisan('activity-logs:prune')->expectsOutput('Deleted 1 records.')->assertSuccessful();
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/audit-file-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useDatabasePath($this->directory.'/database');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
        $app['config']->set('audit_file.path', $this->directory.'/logs');
    }

    private function skipWithoutEnvWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }
}
