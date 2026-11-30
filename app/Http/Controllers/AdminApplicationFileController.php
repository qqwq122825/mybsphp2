<?php

namespace App\Http\Controllers;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Models\Application;
use App\Models\ApplicationFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class AdminApplicationFileController extends Controller
{
    /** @return array<string, mixed> */
    public static function page(string $adminPath, Application $application): array
    {
        $parameters = ['adminPath' => $adminPath, 'application' => $application];
        $rows = ApplicationFile::query()->where('application_id', $application->id)->latest('id')
            ->paginate(20, ['*'], 'file_page');

        return [
            'action' => route('admin.applications.files.store', $parameters), 'csrf' => csrf_token(),
            'list_url' => route('admin.applications.files.index', $parameters),
            'api_url' => url('/api/v2/software/'.$application->code.'/files/FILE_KEY'),
            'rows' => $rows->getCollection()->map(fn (ApplicationFile $file): array => [
                ...$file->only(['public_id', 'file_key', 'version', 'original_name', 'size', 'sha256', 'enabled']),
                'updated_at' => $file->updated_at->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
                'action' => route('admin.applications.files.update', [...$parameters, 'file' => $file]),
                'download_url' => route('admin.applications.files.download', [...$parameters, 'file' => $file]),
            ])->all(),
            'page' => $rows->currentPage(), 'total' => $rows->total(), 'per_page' => $rows->perPage(),
        ];
    }

    public function index(string $adminPath, Application $application): JsonResponse
    {
        return response()->json(self::page($adminPath, $application));
    }

    public function store(Request $request, string $adminPath, Application $application): JsonResponse|RedirectResponse
    {
        $data = $this->validateInput($request, [
            'file_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'version' => ['nullable', 'string', 'max:64'],
            'enabled' => ['required', 'boolean'],
            'file' => ['required', 'file', 'max:102400'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $upload = $request->file('file');
        $path = 'application-files/'.$application->public_id.'/'.Str::uuid().'.bin';
        abort_unless(Storage::disk('local')->putFileAs(dirname($path), $upload, basename($path)), 500, '文件保存失败。');
        try {
            // Serialize uploads/deletes within this software, including first-time duplicate keys.
            [$file, $oldPath] = DB::transaction(function () use ($application, $data, $upload, $path): array {
                Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
                $file = ApplicationFile::query()->firstOrNew(['application_id' => $application->id, 'file_key' => $data['file_key']]);
                $oldPath = $file->path;
                $file->fill([
                    'public_id' => $file->public_id ?? (string) Str::ulid(), 'version' => $data['version'] ?? null,
                    'original_name' => mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $upload->getClientOriginalName()))), 0, 200) ?: 'download.bin',
                    'path' => $path, 'size' => $upload->getSize(), 'sha256' => hash_file('sha256', $upload->getRealPath()),
                    'enabled' => $data['enabled'],
                ])->save();

                return [$file, $oldPath];
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }
        $this->audit($request, $application, $file, 'application.file_uploaded');

        return $this->result($request, $adminPath, $application, '文件已上传；相同文件标识会替换旧文件。');
    }

    public function update(Request $request, string $adminPath, Application $application, ApplicationFile $file): JsonResponse|RedirectResponse
    {
        abort_unless($file->application_id === $application->id, 404);
        $data = $this->validateInput($request, ['enabled' => ['required', 'boolean']]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $file->update($data);
        $this->audit($request, $application, $file, 'application.file_status_updated');

        return $this->result($request, $adminPath, $application, '文件状态已更新。');
    }

    public function destroy(Request $request, string $adminPath, Application $application, ApplicationFile $file): JsonResponse|RedirectResponse
    {
        abort_unless($file->application_id === $application->id, 404);
        $path = DB::transaction(function () use ($application, $file): string {
            Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $current = ApplicationFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            $current->delete();

            return $current->path;
        });
        Storage::disk('local')->delete($path);
        $this->audit($request, $application, $file, 'application.file_deleted');

        return $this->result($request, $adminPath, $application, '文件已删除，原下载地址立即失效。');
    }

    public function download(string $adminPath, Application $application, ApplicationFile $file): BinaryFileResponse
    {
        abort_unless($file->application_id === $application->id && Storage::disk('local')->exists($file->path), 404);

        return response()->download(Storage::disk('local')->path($file->path), $file->original_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param  array<string, array<int, string>>  $rules
     * @return array<string, mixed>|JsonResponse
     */
    private function validateInput(Request $request, array $rules): array|JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails() && $request->expectsJson()) {
            return response()->json(['message' => '请检查文件参数。', 'errors' => $validator->errors()], 422);
        }

        return $validator->validate();
    }

    private function result(Request $request, string $adminPath, Application $application, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json([...self::page($adminPath, $application), 'message' => $message])
            : redirect()->route('admin.applications.edit', ['adminPath' => $adminPath, 'application' => $application, 'config_tab' => 'files'])->with('success', $message);
    }

    private function audit(Request $request, Application $application, ApplicationFile $file, string $action): void
    {
        app(AuditLogger::class)->record(new AuditEvent(
            action: $action, targetType: 'application_file', targetId: $file->public_id,
            applicationId: (int) $application->id, after: $file->only(['file_key', 'version', 'sha256', 'size', 'enabled']),
        ), $request);
    }
}
