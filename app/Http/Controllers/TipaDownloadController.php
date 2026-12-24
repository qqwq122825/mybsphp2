<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final class TipaDownloadController extends Controller
{
    private const RETRY_SECONDS = 30;

    public function __invoke(Request $request, string $token): Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if (! $request->isMethod('GET')) {
            return response('', 405, $headers + ['Allow' => 'GET']);
        }
        if (str_contains($request->header('Sec-Purpose', '').$request->header('Purpose', ''), 'prefetch')) {
            return response('', 204, $headers);
        }

        $now = now();
        $retryCutoff = $now->copy()->subSeconds(self::RETRY_SECONDS);
        $link = DB::table('tipa_links')->where('token_hash', hash('sha256', $token));
        $file = (clone $link)->join('tipa_files', 'tipa_files.id', '=', 'tipa_links.tipa_file_id')
            ->join('applications', 'applications.id', '=', 'tipa_files.application_id')
            ->whereNull('applications.deleted_at')->where('tipa_links.expires_at', '>', $now)
            ->where(static fn ($query) => $query->whereNull('tipa_links.used_at')
                ->orWhere('tipa_links.used_at', '>', $retryCutoff))
            ->first(['tipa_files.path', 'tipa_files.original_name']);
        $disk = Storage::disk('local');
        $gone = response('该链接已不可用', 410, $headers);
        if (! $file || ! $disk->exists($file->path)) {
            return $gone;
        }

        $download = new BinaryFileResponse($disk->path($file->path), 200,
            $headers + ['Content-Type' => 'application/octet-stream'], false);
        $download->setContentDisposition('attachment', $file->original_name, 'download.tipa');
        // Let the framework serve valid byte ranges. Unsatisfiable requests
        // must not consume the first-download window.
        $size = $download->getFile()->getSize();
        $range = $request->header('Range', '');
        $ifRange = $request->header('If-Range');
        $rangeApplies = $ifRange === null || $ifRange === $download->getEtag()
            || $ifRange === $download->getLastModified()?->format('D, d M Y H:i:s').' GMT';
        if ($rangeApplies && preg_match('/^bytes=(\d+)-(\d*)$/D', $range, $bounds)
            && ((float) $bounds[1] >= $size
                || ($bounds[2] !== '' && (float) $bounds[1] > (float) $bounds[2]))) {
            return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
        }
        $download->prepare($request);
        if ($download->getStatusCode() === 416) {
            return $download;
        }

        // Only the first accepted GET fixes the retry deadline. Concurrent or
        // later GETs may reuse that window, but must never restart its clock.
        $now = now();
        $claimed = (clone $link)->whereNull('used_at')->where('expires_at', '>', $now)
            ->update(['used_at' => $now, 'expires_at' => $now->copy()->addSeconds(self::RETRY_SECONDS)]);
        if ($claimed !== 1) {
            $retryIsValid = (clone $link)->whereNotNull('used_at')
                ->where('used_at', '>', $now->copy()->subSeconds(self::RETRY_SECONDS))
                ->where('expires_at', '>', $now)->exists();
            if (! $retryIsValid) {
                return $gone;
            }
        }

        return $download;
    }
}
