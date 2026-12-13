<?php

namespace Tests\Unit;

use App\Jobs\ProcessLegacyMediaUpload;
use App\Services\Media\MediaQueueDispatcher;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MediaQueueDispatcherTest extends TestCase
{
    public function test_legacy_upload_event_dispatches_to_laravel_queue(): void
    {
        Queue::fake();

        $accepted = MediaQueueDispatcher::publish('media.upload.process', [
            'filemanager_id' => 42,
            'file_path' => 'posters/example.jpg',
            'file_type' => 'image',
        ]);

        $this->assertTrue($accepted);
        Queue::assertPushedOn('default', ProcessLegacyMediaUpload::class);
    }

    public function test_unknown_media_event_is_rejected(): void
    {
        $this->assertFalse(MediaQueueDispatcher::publish('media.unknown', []));
    }
}
