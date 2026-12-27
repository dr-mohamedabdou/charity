<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Documents\Models\Document;
use App\Domain\Documents\Scanning\DocumentScanner;
use App\Domain\Documents\Services\DocumentService;
use App\Domain\Finance\Models\FinancialTransaction;
use App\Domain\Identity\Services\AccessControl;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class FinancialDocumentController extends Controller
{
    public function store(Request $request, FinancialTransaction $transaction, DocumentService $service): JsonResponse
    {
        return response()->json($this->present($request, $service->upload($request->user(), $transaction, $request->all())), 201);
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

        return (array) $states;
    }

    private function present(Request $request, Document $document): array
    {
        return [
            ...$document->toArray(),
            'state' => DB::table('document_states')->where('document_id', $document->id)->value('state'),
            ...(Gate::allows(DocumentService::VIEW_SENSITIVE) ? ['original_name' => $document->original_name] : []),
        ];
    }
}
