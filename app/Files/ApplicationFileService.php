<?php

namespace App\Files;

use App\Accounts\AccountAuthException;
use App\Models\Application;
use App\Models\ApplicationFile;
use App\Sessions\ClientSessionService;
use Illuminate\Support\Facades\Crypt;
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

    /** @return array<string, mixed> */
    public function metadata(Application $application, string $key, string $handle, string $device): array
    {
        $this->authorize($application, $handle, $device);
        $file = ApplicationFile::query()->where('application_id', $application->id)
            ->where('file_key', $key)->where('enabled', true)->first();
        if (! $file || ! Storage::disk('local')->exists($file->path)) {
            throw new AccountAuthException('FILE_NOT_FOUND', '文件不存在或已停用。', 404);
        }
        $expires = now()->addMinutes(5);

        return [
            'file_key' => $file->file_key, 'version' => $file->version,
            'name' => $file->original_name, 'size' => $file->size, 'sha256' => $file->sha256,
            'expires_at' => $expires->utc()->toISOString(),
            'download_url' => URL::temporarySignedRoute('client.files.download', $expires, [
                'application' => $application, 'file' => $file, 'sha256' => $file->sha256,
                // Never expose the reusable session handle in a URL or server access log.
                'access' => Crypt::encryptString(json_encode(['handle' => $handle, 'device' => $device], JSON_THROW_ON_ERROR)),
            ]),
        ];
    }
}
