<?php

namespace App\Http\Controllers;

use App\Accounts\AccountAuthException;
use App\Files\ApplicationFileService;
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
    public function current(Request $request, Application $application, ApplicationFileService $files): JsonResponse
    {
        return $this->show($request, $application, '', $files);
    }

    public function show(Request $request, Application $application, string $fileKey, ApplicationFileService $files): JsonResponse
    {
        $data = $request->validate([
            'BSphpSeSsL' => ['required', 'string', 'size:64'],
            'device_id' => ['required', 'string', 'max:160'],
        ]);
        try {
            return ApiResponse::success($files->metadata($application, $fileKey, $data['BSphpSeSsL'], $data['device_id']))
                ->header('Cache-Control', 'no-store, private');
        } catch (AccountAuthException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status)
                ->header('Cache-Control', 'no-store, private');
        }
    }

    public function download(Request $request, Application $application, ApplicationFile $file, ApplicationFileService $files): BinaryFileResponse|JsonResponse
    {
        abort_unless($file->application_id === $application->id && $file->enabled, 404);
        abort_unless(hash_equals($file->sha256, (string) $request->query('sha256', '')), 404);
        try {
            $access = json_decode(Crypt::decryptString((string) $request->query('access', '')), true, 8, JSON_THROW_ON_ERROR);
            $files->authorize($application, (string) ($access['handle'] ?? ''), (string) ($access['device'] ?? ''));
        } catch (DecryptException|JsonException $exception) {
            return ApiResponse::error('FILE_SESSION_INVALID', '下载凭证无效。', 401);
        } catch (AccountAuthException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status);
        }
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        return response()->download(Storage::disk('local')->path($file->path), $file->original_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
