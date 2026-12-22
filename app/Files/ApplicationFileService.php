<?php

namespace App\Files;

use App\Accounts\AccountAuthException;
use App\Models\Application;
use App\Models\ApplicationFile;
use App\Sessions\ClientSessionService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

final class ApplicationFileService
{
    public function authorize(Application $application, string $handle, string $device): void
    {
        if (trim($device) === '') {
            throw new AccountAuthException('INVALID_SESSION', '设备标识不能为空。', 401);
        }
        if ($application->status !== 'active') {
            throw new AccountAuthException('APP_DISABLED', $application->closedMessage(), 403);
        }
        // Obtaining BSphpSeSsL.in alone does not grant access: it must be bound by login.
        if (app(ClientSessionService::class)->heartbeat($application, $handle, $device)['code'] !== '5031') {
            throw new AccountAuthException('FILE_SESSION_INVALID', '请先登录，或重新验证授权。', 401);
        }
    }

    /**
     * @param  array{version:string,build:string,protocol:string,check_only:bool}|null  $cached
     * @return array<string, mixed>
     */
    public function metadata(Application $application, string $key, string $handle, string $device, string $ip, ?array $cached = null): array
    {
        $this->authorize($application, $handle, $device);
        $file = ApplicationFile::query()->where('application_id', $application->id)
            ->when($key !== '', fn ($query) => $query->where('file_key', $key))
            ->where('enabled', true)->latest('id')->first();
        if (! $file || ! Storage::disk('local')->exists($file->path)) {
            throw new AccountAuthException('FILE_NOT_FOUND', '文件不存在或已停用。', 404);
        }
        $base = ['name' => $file->original_name, 'size' => $file->size, 'sha256' => $file->sha256];
        if ($cached !== null) {
            foreach (['version', 'build'] as $field) {
                if ($cached[$field] !== '' && (strlen($cached[$field]) > 32 || ! preg_match('/\A[0-9]+(?:\.[0-9]+){0,2}\z/', $cached[$field]))) {
                    throw new AccountAuthException('FILE_CACHE_VERSION_INVALID', '缓存版本格式无效。', 422);
                }
            }
            $release = app(MachOReleaseMetadata::class)->read(Storage::disk('local')->path($file->path));
            if ($release === null) {
                throw new AccountAuthException('FILE_RELEASE_METADATA_MISSING', '当前文件未包含有效 mdh 版本元数据。', 409);
            }
            $hasCache = $cached['version'] !== '' && $cached['build'] !== '' && $cached['protocol'] !== '';
            $different = $cached['version'] !== $release['version'] || $cached['build'] !== $release['build'] || $cached['protocol'] !== (string) $release['protocol'];
            $needsDownload = ! $hasCache || ($file->force_update && $different);
            $base += ['version_check' => 1, 'release' => $release, 'force_update' => (bool) $file->force_update, 'need_download' => $needsDownload];
            // Checking a version must not consume a5-second ticket before the client is ready.
            if ($cached['check_only'] || ! $needsDownload) {
                return $base;
            }
        }
        $expires = now()->addSeconds(5);
        $access = Crypt::encryptString(json_encode(['handle' => $handle, 'device' => $device, 'ip_hash' => hash('sha256', $ip)], JSON_THROW_ON_ERROR));
        // Durable tickets, not cache flags: eviction/restarts cannot make a used link valid again.
        DB::table('application_file_downloads')->where('expires_at', '<=', now())->delete();
        DB::table('application_file_downloads')->insert([
            'token_hash' => hash('sha256', $access), 'application_file_id' => $file->id,
            'expires_at' => $expires, 'consumed_at' => null,
        ]);

        return [
            ...$base,
            'expires_at' => $expires->utc()->toISOString(),
            'download_url' => URL::temporarySignedRoute('client.files.download', $expires, [
                'application' => $application, 'file' => $file, 'sha256' => $file->sha256,
                // Never expose the reusable session handle in a URL or server access log.
                'access' => $access,
            ]),
        ];
    }

    public function claimDownload(ApplicationFile $file, string $access): bool
    {
        // A single conditional UPDATE elects exactly one winner, including concurrent requests.
        return DB::table('application_file_downloads')
            ->where('token_hash', hash('sha256', $access))
            ->where('application_file_id', $file->id)
            ->whereNull('consumed_at')->where('expires_at', '>', now())
            ->update(['consumed_at' => now()]) === 1;
    }
}
