<?php

namespace App\Files;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Models\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class TipaLinkIssuer
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Call only after the controller has authorized the selected application. */
    public function issue(Request $request, Application $application, string $tipa, bool $asAgent = false): JsonResponse
    {
        return DB::transaction(function () use ($application, $tipa, $request, $asAgent) {
            $file = DB::table('tipa_files')->where('application_id', $application->id)
                ->where('public_id', $tipa)->lockForUpdate()->first();
            abort_unless($file && Storage::disk('local')->exists($file->path), 404);
            $token = bin2hex(random_bytes(32));
            $expires = now()->addHour();
            DB::table('tipa_links')->where('tipa_file_id', $file->id)->where('expires_at', '<=', now())->delete();
            DB::table('tipa_links')->insert([
                'tipa_file_id' => $file->id, 'token_hash' => hash('sha256', $token), 'expires_at' => $expires,
            ]);
            $this->audit->record(new AuditEvent(
                action: $asAgent ? 'agent.tipa_link_created' : 'application.tipa_link_created',
                targetType: 'tipa_file', targetId: $tipa, applicationId: $application->id,
                actorRole: $asAgent ? 'agent' : null,
            ), $request);

            return response()->json([
                'url' => route('tipa.download', ['token' => $token]),
                'expires_at' => $expires->setTimezone('Asia/Shanghai')->toDateTimeString(),
            ], 201)->header('Cache-Control', 'private, no-store');
        });
    }
}
