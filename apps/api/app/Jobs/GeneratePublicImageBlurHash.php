<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use kornrunner\Blurhash\Blurhash;

final class GeneratePublicImageBlurHash implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        private readonly string $table,
        private readonly string $recordId,
        private readonly string $imageUrl,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $allowedTables = ['entertainments', 'episodes', 'banners', 'videos', 'filemanagers'];
        if (! in_array($this->table, $allowedTables, true)) {
            return;
        }

        $path = parse_url($this->imageUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/storage/')) {
            return;
        }
        $relative = rawurldecode(substr($path, strlen('/storage/')));
        $segments = explode('/', $relative);
        if ($relative === '' || str_contains($relative, "\0") || in_array('..', $segments, true) || in_array('.', $segments, true)) {
            return;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($relative)) {
            return;
        }
        $contents = $disk->get($relative);
        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            return;
        }

        $scale = min(1, 32 / max(imagesx($source), imagesy($source)));
        $width = max(1, (int) round(imagesx($source) * $scale));
        $height = max(1, (int) round(imagesy($source) * $scale));
        $thumbnail = imagecreatetruecolor($width, $height);
        imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        imagedestroy($source);

        $pixels = [];
        for ($y = 0; $y < $height; $y++) {
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($thumbnail, $x, $y);
                $row[] = [($color >> 16) & 0xff, ($color >> 8) & 0xff, $color & 0xff];
            }
            $pixels[] = $row;
        }
        imagedestroy($thumbnail);

        DB::table($this->table)->where('id', $this->recordId)->update([
            'blurhash' => Blurhash::encode($pixels, 4, 3),
            'updated_at' => now(),
        ]);
    }
}
