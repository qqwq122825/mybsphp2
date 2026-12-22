<?php

namespace App\Http\Controllers;

use App\Accounts\AccountAuthException;
use App\Files\ApplicationFileService;
use App\Files\FileDownloadClientIp;
use App\Http\ApiResponse;
use App\Models\Application;
use App\Models\ApplicationFile;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use JsonException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ClientFileController extends Controller
{
    public function download(Request $request, Application $application, ApplicationFile $file, ApplicationFileService $files): BinaryFileResponse|JsonResponse
    {
        abort_unless($file->application_id === $application->id && $file->enabled, 404);
        abort_unless(hash_equals($file->sha256, (string) $request->query('sha256', '')), 404);
        try {
            $access = json_decode(Crypt::decryptString((string) $request->query('access', '')), true, 8, JSON_THROW_ON_ERROR);
            $files->authorize($application, (string) ($access['handle'] ?? ''), (string) ($access['device'] ?? ''));
            $ip = app(FileDownloadClientIp::class)->resolve($request);
            if (! hash_equals((string) ($access['ip_hash'] ?? ''), hash('sha256', $ip))) {
                throw new AccountAuthException('FILE_DOWNLOAD_IP_MISMATCH', '下载 IP 与申请时不一致，请重新申请。', 403);
            }
        } catch (DecryptException|JsonException $exception) {
            return ApiResponse::error('FILE_SESSION_INVALID', '下载凭证无效。', 401);
        } catch (AccountAuthException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status);
        }
        abort_unless(Storage::disk('local')->exists($file->path), 404);
        // One GET claims the ticket before streaming. HEAD/range probes must not consume it.
        abort_unless($request->isMethod('GET'), 405);
        abort_if($request->headers->has('Range'), 416);
        if (! $files->claimDownload($file, (string) $request->query('access', ''))) {
            return ApiResponse::error('FILE_DOWNLOAD_USED', '下载链接已使用或失效，请重新申请。', 410)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->download(Storage::disk('local')->path($file->path), $file->original_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
