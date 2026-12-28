<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * What a run left to be downloaded: a file, or an archive of many. It goes
 * away by itself after some days.
 */
class PipelineArtifact extends Model
{
    protected $fillable = ['name', 'php', 'file', 'path', 'size', 'expires_at'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'expires_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<PipelineRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'pipeline_run_id');
    }

    public static function directory(): string
    {
        return rtrim((string) config('hub.pipelines.path'), '/').'/artifacts';
    }

    public function location(): string
    {
        return self::directory().'/'.$this->path;
    }

    public function download(): BinaryFileResponse
    {
        abort_unless($this->expires_at->isFuture() && is_file($this->location()), 404);

        // Whatever a pipeline wrote is a download, and never a page of this site
        return response()->download($this->location(), $this->file, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Remove the expired ones, and the files of runs that are not there any more. */
    public static function prune(): int
    {
        $expired = self::where('expires_at', '<=', now())->get();

        foreach ($expired as $artifact) {
            File::delete($artifact->location());
            $artifact->delete();
        }

        foreach (is_dir(self::directory()) ? File::directories(self::directory()) : [] as $directory) {
            if (self::where('pipeline_run_id', (int) basename($directory))->doesntExist() && filemtime($directory) < time() - 86400) {
                File::deleteDirectory($directory);
            }
        }

        return $expired->count();
    }
}
