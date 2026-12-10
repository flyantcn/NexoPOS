<?php

namespace Modules\NsMultiStore\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanupImportFilesCommand extends Command
{
    protected $signature = 'ns-multistore:cleanup-import-files
                            {--days=7 : 保留天数，默认 7}
                            {--dry-run : 仅列出不删除}';

    protected $description = '清理导入临时 CSV 文件（默认保留 7 天）';

    public function handle(): int
    {
        $days = filter_var( $this->option( 'days' ), FILTER_VALIDATE_INT );

        if ( $days === false || $days <= 0 ) {
            $this->error( '--days 必须是正整数。' );

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option( 'dry-run' );
        $cutoff = now()->subDays( $days )->getTimestamp();
        $deleted = 0;
        $freedBytes = 0;

        foreach ( [ 'imports', 'imports/errors' ] as $directory ) {
            foreach ( Storage::disk( 'public' )->files( $directory ) as $path ) {
                if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== 'csv' ) {
                    continue;
                }

                $absolutePath = Storage::disk( 'public' )->path( $path );

                if ( ! is_file( $absolutePath ) ) {
                    continue;
                }

                $mtime = filemtime( $absolutePath );

                if ( $mtime === false || $mtime >= $cutoff ) {
                    continue;
                }

                $size = (int) filesize( $absolutePath );
                $mtimeLabel = date( 'Y-m-d H:i:s', $mtime );

                if ( $dryRun ) {
                    $this->line( "将删除：{$path}（{$size} B，{$mtimeLabel}）" );
                    $deleted++;
                    $freedBytes += $size;

                    continue;
                }

                if ( Storage::disk( 'public' )->delete( $path ) ) {
                    $this->line( "删除：{$path}（{$size} B，{$mtimeLabel}）" );
                    $deleted++;
                    $freedBytes += $size;
                }
            }
        }

        $verb = $dryRun ? '将删除' : '删除';
        $prefix = $dryRun ? '[Dry-run]' : '清理完成';

        $this->info( sprintf( '%s：%s %d 个文件，释放 %s', $prefix, $verb, $deleted, $this->formatBytes( $freedBytes ) ) );

        return self::SUCCESS;
    }

    private function formatBytes( int $bytes ): string
    {
        return number_format( $bytes / 1024, 1 ) . ' KB';
    }
}
