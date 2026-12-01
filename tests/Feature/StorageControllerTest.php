<?php

namespace Tests\Feature;

use App\Http\Controllers\StorageController;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageControllerTest extends TestCase
{
    public function test_private_local_disk_is_not_reported_as_a_verified_r2_bucket(): void
    {
        Storage::fake('public');
        Storage::fake('private_uploads');
        config(['filesystems.disks.private_uploads.driver' => 'local']);

        $data = app(StorageController::class)->status()->getData(true)['data'];

        $this->assertFalse($data['privado']['ok']);
        $this->assertSame('local', $data['privado']['driver']);
        $this->assertStringContainsString('PRIVATE_FILESYSTEM_DRIVER=s3', $data['privado']['diagnostico']);
        $this->assertFalse($data['listo']);
        $this->assertDirectoryDoesNotExist(storage_path('app/private/uploads/viti-health'));
    }

    public function test_storage_probe_reports_bucket_fields_without_credentials(): void
    {
        Storage::fake('public');
        Storage::fake('private_uploads');
        config([
            'filesystems.disks.public.driver' => 'local',
            'filesystems.disks.private_uploads.driver' => 'local',
            'filesystems.disks.private_uploads.key' => 'not-returned',
            'filesystems.disks.private_uploads.secret' => 'not-returned',
        ]);

        $data = app(StorageController::class)->status()->getData(true)['data'];

        $this->assertArrayHasKey('privado', $data);
        $this->assertArrayHasKey('publico', $data);
        $this->assertArrayNotHasKey('key', $data['configuracion']);
        $this->assertArrayNotHasKey('secret', $data['configuracion']);
    }
}
