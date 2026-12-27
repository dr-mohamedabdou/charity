<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Documents\DownloadRefused;
use App\Domain\Documents\Models\Document;
use App\Domain\Documents\Scanning\DocumentScanner;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\DocumentService;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Identity\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;

class FinancialDocumentController extends Controller
{
    public function __construct(private readonly DocumentAccess $documents) {}

    public function index(Request $request, FinancialTransaction $transaction): array
    {
        return $this->documents->list($request->user(), $transaction);
    }

    /** Always a download, never a page of ours: a PDF can contain scripts. */
    public function download(Request $request, Document $document): Response|JsonResponse
    {
        try {
            $contents = $this->documents->download($request->user(), $document);
        } catch (DownloadRefused $e) {
            // A response and no exception, so that the record of the refusal is committed.
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        // In one piece and not streamed: it leaves only after the record of the download is committed.
        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $this->documents->fileName($request->user(), $document), $this->documents->plainName($document)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function history(Request $request, Document $document): LengthAwarePaginator
    {
        return $this->documents->history($request->user(), $document);
    }

    public function sensitivity(Request $request, Document $document): array
    {
        $this->documents->markSensitive($request->user(), $document, $request->all());

        return $this->documents->describe($request->user(), $document);
    }

    public function store(Request $request, FinancialTransaction $transaction, DocumentService $service): JsonResponse
    {
        return response()->json($this->documents->describe($request->user(), $service->upload($request->user(), $transaction, $request->all())), 201);
    }

    /** Whether files wait in vain, for the organization's administrators. */
    public function scanning(Request $request, AccessControl $access): array
    {
        abort_unless($access->hasOrganizationWideAccess($request->user()), 403);

        $states = DB::selectOne(<<<'SQL'
            select count(*) filter (where s.state = 'waiting') as waiting, min(d.created_at) filter (where s.state = 'waiting') as waiting_since,
                coalesce(bool_or(s.state = 'waiting' and d.created_at < now() - interval '15 minutes'), false) as is_delayed,
                count(*) filter (where s.state = 'failed' and (select count(*) from document_scans a where a.tenant_id = d.tenant_id and a.document_id = d.id) >= ?) as gave_up,
                count(*) filter (where s.state = 'infected') as infected
            from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
            SQL, [DocumentScanner::ATTEMPTS]);

        // So that someone can look into it. The latest first.
        $blocked = DB::select(<<<'SQL'
            select d.id, l.financial_transaction_id, s.state, last.scanned_at,
                exists (select 1 from document_scans c where c.tenant_id = d.tenant_id and c.document_id = d.id and c.result = 'clean') as was_clean
            from documents d join document_states s on s.tenant_id = d.tenant_id and s.document_id = d.id
            join financial_transaction_documents l on l.tenant_id = d.tenant_id and l.document_id = d.id
            cross join lateral (select max(scanned_at) as scanned_at from document_scans a where a.tenant_id = d.tenant_id and a.document_id = d.id) last
            where s.state in ('infected', 'unscannable', 'failed') order by last.scanned_at desc, d.id limit 50
            SQL);

        return [...(array) $states, 'blocked' => $blocked];
    }
}
