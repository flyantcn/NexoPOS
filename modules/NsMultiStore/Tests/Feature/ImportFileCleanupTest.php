<?php

namespace Modules\NsMultiStore\Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportFileCleanupTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_deletes_only_csv_files_older_than_retention(): void
    {
        Storage::fake( 'public' );
        Carbon::setTestNow( '2026-12-10 03:00:00' );

        $old = now()->subDays( 8 )->getTimestamp();
        $today = now()->getTimestamp();

        $this->createFile( 'imports/old-a.csv', $old );
        $this->createFile( 'imports/old-b.csv', $old );
        $this->createFile( 'imports/new-a.csv', $today );
        $this->createFile( 'imports/new-b.csv', $today );
        $this->createFile( 'imports/errors/old-error.csv', $old );
        $this->createFile( 'imports/errors/new-error.csv', $today );

        $exit = Artisan::call( 'ns-multistore:cleanup-import-files' );

        $this->assertSame( Command::SUCCESS, $exit );
        $this->assertFalse( Storage::disk( 'public' )->exists( 'imports/old-a.csv' ) );
        $this->assertFalse( Storage::disk( 'public' )->exists( 'imports/old-b.csv' ) );
        $this->assertFalse( Storage::disk( 'public' )->exists( 'imports/errors/old-error.csv' ) );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/new-a.csv' ) );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/new-b.csv' ) );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/errors/new-error.csv' ) );
        $this->assertStringContainsString( '清理完成', Artisan::output() );
    }

    public function test_dry_run_lists_old_files_without_deleting_them(): void
    {
        Storage::fake( 'public' );
        Carbon::setTestNow( '2026-12-10 03:00:00' );

        $this->createFile( 'imports/old.csv', now()->subDays( 8 )->getTimestamp() );

        $exit = Artisan::call( 'ns-multistore:cleanup-import-files', [ '--dry-run' => true ] );

        $this->assertSame( Command::SUCCESS, $exit );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/old.csv' ) );
        $this->assertStringContainsString( '将删除', Artisan::output() );
    }

    public function test_days_option_changes_retention(): void
    {
        Storage::fake( 'public' );
        Carbon::setTestNow( '2026-12-10 03:00:00' );

        $this->createFile( 'imports/two-days-old.csv', now()->subDays( 2 )->getTimestamp() );
        $this->createFile( 'imports/today.csv', now()->getTimestamp() );

        $exit = Artisan::call( 'ns-multistore:cleanup-import-files', [ '--days' => 1 ] );

        $this->assertSame( Command::SUCCESS, $exit );
        $this->assertFalse( Storage::disk( 'public' )->exists( 'imports/two-days-old.csv' ) );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/today.csv' ) );
    }

    public function test_invalid_days_are_rejected(): void
    {
        Storage::fake( 'public' );

        foreach ( [ 0, -1 ] as $days ) {
            $exit = Artisan::call( 'ns-multistore:cleanup-import-files', [ '--days' => $days ] );

            $this->assertSame( Command::FAILURE, $exit );
            $this->assertStringContainsString( '正整数', Artisan::output() );
        }
    }

    public function test_non_csv_files_are_not_deleted(): void
    {
        Storage::fake( 'public' );
        Carbon::setTestNow( '2026-12-10 03:00:00' );

        $this->createFile( 'imports/notes.txt', now()->subDays( 30 )->getTimestamp() );

        $exit = Artisan::call( 'ns-multistore:cleanup-import-files' );

        $this->assertSame( Command::SUCCESS, $exit );
        $this->assertTrue( Storage::disk( 'public' )->exists( 'imports/notes.txt' ) );
    }

    public function test_directories_are_not_deleted(): void
    {
        Storage::fake( 'public' );
        Carbon::setTestNow( '2026-12-10 03:00:00' );

        Storage::disk( 'public' )->makeDirectory( 'imports/keep' );
        $this->createFile( 'imports/keep/old.csv', now()->subDays( 30 )->getTimestamp() );

        $exit = Artisan::call( 'ns-multistore:cleanup-import-files' );

        $this->assertSame( Command::SUCCESS, $exit );
        $this->assertTrue( is_dir( Storage::disk( 'public' )->path( 'imports/keep' ) ) );
    }

    private function createFile( string $path, int $timestamp, string $content = 'sample' ): void
    {
        Storage::disk( 'public' )->put( $path, $content );

        $absolutePath = Storage::disk( 'public' )->path( $path );

        touch( $absolutePath, $timestamp );
        clearstatcache( true, $absolutePath );
    }
}
