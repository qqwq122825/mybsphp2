<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final class TipaDownloadController extends Controller
{
    public function __invoke(Request $request, string $token): Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if (! $request->isMethod('GET')) {
            return response('', 405, $headers + ['Allow' => 'GET']);
        }
        if ($request->hasHeader('Range')) {
            return response('一次性下载不支持断点续传。', 416, $headers);
        }
        if (str_contains($request->header('Sec-Purpose', '').$request->header('Purpose', ''), 'prefetch')) {
            return response('', 204, $headers);
        }

        $link = DB::table('tipa_links')->where('token_hash', hash('sha256', $token))->whereNull('used_at');
        $file = (clone $link)->join('tipa_files', 'tipa_files.id', '=', 'tipa_links.tipa_file_id')
            ->join('applications', 'applications.id', '=', 'tipa_files.application_id')
            ->whereNull('applications.deleted_at')->where('tipa_links.expires_at', '>', now())
            ->first(['tipa_files.path', 'tipa_files.original_name']);
        $disk = Storage::disk('local');
        $gone = response('链接已失效或已使用，请联系发送人重新生成。', 410, $headers);
        if (! $file || ! $disk->exists($file->path)) {
            return $gone;
        }

        $download = new BinaryFileResponse($disk->path($file->path), 200,
            $headers + ['Content-Type' => 'application/octet-stream'], false);
        $download->setContentDisposition('attachment', $file->original_name, 'download.tipa');

        // A conditional write, not the preceding read, decides which request wins.
        $now = now();
        if ($link->where('expires_at', '>', $now)->update(['used_at' => $now]) !== 1) {
            return $gone;
        }

        return $download;
    }
}
