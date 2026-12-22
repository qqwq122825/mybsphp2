<?php

namespace App\Http\Controllers;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Models\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

final class AdminTipaController extends Controller
{
    public function index(string $adminPath, Application $application): JsonResponse
    {
        $files = DB::table('tipa_files')->where('application_id', $application->id)
            ->latest('id')->paginate(20, ['public_id', 'original_name', 'size', 'created_at']);

        return response()->json([
            'rows' => $files->getCollection()->map(function ($file) {
                $file->created_at = Carbon::parse($file->created_at)->setTimezone('Asia/Shanghai')->toDateTimeString();

                return $file;
            }),
            'page' => $files->currentPage(), 'total' => $files->total(), 'per_page' => $files->perPage(),
        ]);
    }

    public function store(Request $request, string $adminPath, Application $application): JsonResponse
    {
        $validator = Validator::make($request->all(), ['file' => ['required', 'file', 'max:102400', 'extensions:tipa']], [
            'file.required' => '请选择要上传的文件。',
            'file.max' => '文件不能超过 100 MB。',
            'file.extensions' => '请选择 .tipa 文件。',
            'file.uploaded' => '上传失败，请检查文件大小和服务器上传限制。',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => '请检查文件。', 'errors' => $validator->errors()], 422);
        }
        $file = $request->file('file');
        if (! class_exists(ZipArchive::class)) {
            return response()->json(['message' => '服务器未安装 PHP ZIP 扩展。'], 503);
        }
        if (! $this->isPackage($file->getPathname())) {
            $message = '无效的 TIPA 包，请检查文件是否完整。';

            return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
        }

        $id = (string) Str::ulid();
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $file->getClientOriginalName());
        $name = (trim(mb_strcut(substr($name ?? '', 0, -5), 0, 200, 'UTF-8'), ' .') ?: 'download').'.tipa';
        $path = $file->storeAs('tipa/'.$application->public_id, $id.'.bin', 'local');
        if (! $path) {
            return response()->json(['message' => '保存文件失败，请检查存储空间。'], 503);
        }
        try {
            DB::transaction(function () use ($application, $id, $name, $path, $file, $request) {
                DB::table('tipa_files')->insert([
                    'public_id' => $id, 'application_id' => $application->id, 'original_name' => $name,
                    'path' => $path, 'size' => $file->getSize(), 'created_at' => now(),
                ]);
                $this->audit($request, $application, $id, 'application.tipa_uploaded');
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return response()->json(['public_id' => $id], 201);
    }

    // Check the package layout without extracting untrusted entries.
    private function isPackage(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (preg_match('~^Payload/[^/]+\.app/Info\.plist\z~', $zip->getNameIndex($i))) {
                    return true;
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    public function issue(Request $request, string $adminPath, Application $application, string $tipa): JsonResponse
    {
        return DB::transaction(function () use ($application, $tipa, $request) {
            $file = $this->lockedFile($application, $tipa);
            abort_unless(Storage::disk('local')->exists($file->path), 404);
            $token = bin2hex(random_bytes(32));
            $expires = now()->addHour();
            DB::table('tipa_links')->where('tipa_file_id', $file->id)->where('expires_at', '<=', now())->delete();
            DB::table('tipa_links')->insert([
                'tipa_file_id' => $file->id, 'token_hash' => hash('sha256', $token), 'expires_at' => $expires,
            ]);
            $this->audit($request, $application, $tipa, 'application.tipa_link_created');

            return response()->json([
                'url' => route('tipa.download', ['token' => $token]),
                'expires_at' => $expires->setTimezone('Asia/Shanghai')->toDateTimeString(),
            ], 201)->header('Cache-Control', 'private, no-store');
        });
    }

    public function destroy(Request $request, string $adminPath, Application $application, string $tipa): JsonResponse
    {
        $file = DB::transaction(function () use ($application, $tipa, $request) {
            $file = $this->lockedFile($application, $tipa);
            DB::table('tipa_files')->where('id', $file->id)->delete();
            $this->audit($request, $application, $tipa, 'application.tipa_deleted');

            return $file;
        });
        if (! Storage::disk('local')->delete($file->path)) {
            report(new \RuntimeException('TIPA storage cleanup failed: '.$tipa));
        }

        return response()->json(['deleted' => true]);
    }

    private function lockedFile(Application $application, string $tipa): object
    {
        $file = DB::table('tipa_files')->where('application_id', $application->id)
            ->where('public_id', $tipa)->lockForUpdate()->first();
        abort_unless($file, 404);

        return $file;
    }

    private function audit(Request $request, Application $application, string $id, string $action): void
    {
        app(AuditLogger::class)->record(new AuditEvent(
            action: $action, targetType: 'tipa_file', targetId: $id, applicationId: $application->id,
        ), $request);
    }
}
