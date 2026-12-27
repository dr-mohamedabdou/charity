<?php

namespace Tests\Feature\Documents;

use App\Domain\Assistance\Services\DistributionService;
use App\Domain\Documents\DocumentStore;
use App\Domain\Identity\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Finance\PaymentTestCase;

/** Receipts for assistance name the people who received it. */
class AssistanceDocumentTest extends PaymentTestCase
{
    use InventedFiles;

    private ?User $reverser = null;

    public function test_they_are_always_sensitive(): void
    {
        Storage::fake(DocumentStore::DISK);
        config(['documents.key' => 'test:'.base64_encode(str_repeat('k', 32)), 'documents.max_disk_usage' => 100]);
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $delivery = $this->act(DistributionService::class, 'deliver', $this->admin, $this->request, $this->delivery([$this->money->id => 5], ['delivery_method' => 'cash', 'account_id' => $box->id]));
        $this->act(DistributionService::class, 'reverse', $this->reverser(),
            $delivery, ['reason' => 'x', 'kind' => 'refund', 'returned_on' => $delivery->distributed_on->toDateString(), 'account_id' => $box->id]);
        $manager = $this->createUser($this->tenantA, 'manager@a.test', ['financial_transactions.view', 'financial_documents.view', 'financial_documents.view_sensitive', 'financial_accounts.oversee'], ['A1']);
        $transactions = $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions')->where('assistance_distribution_id', $delivery->id)->pluck('id'));
        // The payment, and the money that came back.
        $this->assertCount(2, $transactions);

        foreach ($transactions as $transaction) {
            $id = $this->send($this->admin, 'POST', "/financial-transactions/{$transaction}/documents", [
                'file' => UploadedFile::fake()->createWithContent('x.pdf', $this->pdf()), 'client_reference' => (string) Str::uuid(),
            ])->assertCreated()->json('id');
            $this->send($manager, 'POST', "/financial-documents/{$id}/sensitivity", ['is_sensitive' => false])->assertJsonValidationErrors('is_sensitive');
            // Also for direct SQL.
            $this->assertSqlState('23514', fn () => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('document_events')->insert([
                'tenant_id' => $this->tenantA->id, 'document_id' => $id, 'event' => 'marked_ordinary', 'actor_user_id' => $manager->id,
            ])));
        }

        // Nor by marking it before it is known what it belongs to.
        $this->assertSqlState('23514', fn () => $this->markedFirst($transactions[0], $manager->id));
        // One from before that was checked does not count. Only the owner of the tables can bring it about now.
        $this->owner()->statement('ALTER TABLE document_events DISABLE TRIGGER document_events_check');
        try {
            $old = $this->markedFirst($transactions[0], $manager->id);
        } finally {
            $this->owner()->statement('ALTER TABLE document_events ENABLE TRIGGER document_events_check');
        }
        $this->assertTrue($this->withDatabaseTenant($this->tenantA, fn () => DB::table('document_sensitivity')->where('document_id', $old)->value('is_sensitive')));
    }

    /** The money has changed hands. Refusing to record that would make the books wrong. */
    public function test_assistance_and_its_refund_never_wait_for_evidence(): void
    {
        $this->setUpFinance();
        $box = $this->account('BOX', 100);
        $rule = fn (string $kind, string $mode = 'follow_up') => $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => $kind, 'amount_from' => 0, 'mode' => $mode])->assertCreated();
        // Those for ordinary expenses and income do not apply.
        $rule('expense', 'before_posting');
        $rule('income', 'before_posting');
        $deliver = fn () => $this->act(DistributionService::class, 'deliver', $this->admin, $this->request, $this->delivery([$this->money->id => 5], ['delivery_method' => 'cash', 'account_id' => $box->id]));
        $modes = fn (string $delivery) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('financial_transactions as t')->leftJoin('financial_evidence_checks as c', 'c.financial_transaction_id', 't.id')
            ->where('assistance_distribution_id', $delivery)->orderBy('transaction_number')->pluck('c.mode')->all());
        $this->assertSame([null], $modes($deliver()->id));

        $rule('assistance');
        $rule('refund');
        $delivery = $deliver();
        $this->act(DistributionService::class, 'reverse', $this->reverser(), $delivery, ['reason' => 'x', 'kind' => 'refund', 'returned_on' => $delivery->distributed_on->toDateString(), 'account_id' => $box->id]);
        $this->assertSame(['follow_up', 'follow_up'], $modes($delivery->id));
        $wrong = $deliver();
        $this->act(DistributionService::class, 'reverse', $this->reverser(), $wrong, ['reason' => 'x', 'kind' => 'correction']);
        $this->assertSame(['follow_up', null], $modes($wrong->id));
        // The payment and its refund, but not the corrected mistake.
        $this->assertCount(2, $this->send($this->admin, 'GET', '/financial-documents/missing')->assertOk()->json('data'));
    }

    /** Paid before finance was set up, so its refund is income. */
    public function test_money_back_from_an_old_delivery_is_a_refund(): void
    {
        $old = $this->act(DistributionService::class, 'deliver', $this->admin, $this->request, $this->delivery([$this->money->id => 5], ['delivery_method' => 'cash', 'distributed_on' => '2026-06-17']));
        $this->setUpFinance();
        $box = $this->account('BOX');
        foreach (['income' => 'before_posting', 'refund' => 'follow_up'] as $kind => $mode) {
            $this->send($this->admin, 'POST', '/financial-document-rules', ['kind' => $kind, 'amount_from' => 0, 'mode' => $mode])->assertCreated();
        }
        $this->act(DistributionService::class, 'reverse', $this->reverser(), $old, ['reason' => 'x', 'kind' => 'refund', 'returned_on' => '2026-06-19', 'account_id' => $box->id]);
        $this->assertSame(['income'], array_column($this->send($this->admin, 'GET', '/financial-documents/missing')->assertOk()->json('data'), 'type'));
    }

    /** Someone other than the person who delivered. */
    private function reverser(): User
    {
        return $this->reverser ??= $this->createUser($this->tenantA, 'reverser@a.test', ['assistance_distributions.reverse', 'financial_transactions.reverse', 'financial_accounts.oversee'], ['A1']);
    }

    /** With direct SQL, as the application's role. */
    private function markedFirst(string $transaction, string $by): string
    {
        return $this->withDatabaseTenant($this->tenantA, function () use ($transaction, $by) {
            [$own, $id] = [['tenant_id' => $this->tenantA->id], (string) Str::uuid()];
            DB::table('documents')->insert([...$own, 'id' => $id, 'storage' => 'local', 'encryption_key' => 'test', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf',
                'size_bytes' => 5, 'sha256' => str_repeat('a', 64), 'client_reference' => (string) Str::uuid(), 'uploaded_by_user_id' => $this->admin->id]);
            foreach (['uploaded' => $this->admin->id, 'marked_ordinary' => $by] as $event => $user) {
                DB::table('document_events')->insert([...$own, 'document_id' => $id, 'event' => $event, 'actor_user_id' => $user]);
            }
            DB::table('financial_transaction_documents')->insert([...$own, 'document_id' => $id, 'financial_transaction_id' => $transaction]);

            return $id;
        });
    }
}
