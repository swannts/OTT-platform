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

final class ProcessLegacyMediaUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        private readonly int $filemanagerId,
        private readonly string $filePath,
        private readonly string $fileType,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $values = ['status' => 1, 'updated_at' => now()];
        $extension = strtolower(pathinfo($this->filePath, PATHINFO_EXTENSION));
        if ($this->fileType === 'image' || in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $path = parse_url($this->filePath, PHP_URL_PATH) ?: $this->filePath;
            $path = ltrim(str_replace('\\', '/', $path), '/');
            if (str_starts_with($path, 'storage/')) $path = substr($path, strlen('storage/'));
            if (str_starts_with($path, 'public/')) $path = substr($path, strlen('public/'));
            $contents = Storage::disk('public')->exists($path) ? Storage::disk('public')->get($path) : null;
            if (is_string($contents) && ($source = @imagecreatefromstring($contents)) !== false) {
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
                $values['blurhash'] = Blurhash::encode($pixels, 4, 3);
            }
        }

        DB::table('filemanagers')->where('id', $this->filemanagerId)->update($values);
    }
}
