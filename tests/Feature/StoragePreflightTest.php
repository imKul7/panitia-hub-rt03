<?php

namespace Tests\Feature;

use App\Support\PrivateStorage;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class StoragePreflightTest extends TestCase
{
    public function test_preflight_fails_closed_when_private_storage_root_is_unset(): void
    {
        config([
            'filesystems.private_disk' => 'local',
            'filesystems.private_storage_root' => '',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RT03_PRIVATE_STORAGE_ROOT');
        PrivateStorage::assertProductionReady(false);
    }

    public function test_preflight_rejects_ephemeral_app_and_tmp_paths(): void
    {
        foreach ([storage_path('app/private'), '/app/storage/app/private', '/tmp/rt03-private'] as $ephemeralPath) {
            config([
                'filesystems.private_disk' => 'local',
                'filesystems.private_storage_root' => $ephemeralPath,
            ]);
            try {
                PrivateStorage::assertProductionReady(false);
                $this->fail("Expected ephemeral path '{$ephemeralPath}' to be rejected.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('ephemeral', $e->getMessage());
            }
        }
    }

    public function test_preflight_fails_closed_for_unconfigured_s3_disk(): void
    {
        config([
            'filesystems.private_disk' => 's3',
            'filesystems.disks.s3.bucket' => null,
        ]);

        $this->expectException(RuntimeException::class);
        PrivateStorage::assertProductionReady(false);
    }

    public function test_explicit_recovery_storage_root_is_honored_for_s3_or_dedicated_recovery_volume(): void
    {
        $original = config('filesystems.recovery_storage_root');
        try {
            config(['filesystems.recovery_storage_root' => '/data/rt03-recovery']);
            $this->assertSame('/data/rt03-recovery', PrivateStorage::recoveryRoot());
        } finally {
            config(['filesystems.recovery_storage_root' => $original]);
        }
    }

    public function test_preflight_passes_write_read_delete_probe_on_isolated_external_root(): void
    {
        $isolatedRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rt03-preflight-test-'.uniqid();
        // On Linux /tmp is blocked as ephemeral; use a sibling path outside base_path() and /tmp when possible.
        if (str_starts_with(str_replace('\\', '/', $isolatedRoot), '/tmp/')) {
            $isolatedRoot = dirname(base_path()).DIRECTORY_SEPARATOR.'rt03-preflight-test-'.uniqid();
        }
        File::ensureDirectoryExists($isolatedRoot);

        try {
            config([
                'filesystems.private_disk' => 'local',
                'filesystems.private_storage_root' => $isolatedRoot,
                'filesystems.disks.local.root' => $isolatedRoot,
            ]);

            $result = PrivateStorage::assertProductionReady(false);
            $this->assertTrue($result['probe_ok']);
            $this->assertSame('local', $result['disk']);
            // Probe file must be cleaned up automatically.
            $this->assertSame([], File::allFiles($isolatedRoot));
        } finally {
            File::deleteDirectory($isolatedRoot);
        }
    }
}
