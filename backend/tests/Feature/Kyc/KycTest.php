<?php

namespace Tests\Feature\Kyc;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Kyc\Models\KycDocument;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KycTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @return array<string, mixed> */
    private function form(array $over = []): array
    {
        return [
            'id_type' => 'national_id',
            'id_number' => '01020304050',
            'full_name' => 'سارة محمود الأحمد',
            'birth_date' => '1994-03-01',
            'front' => UploadedFile::fake()->image('front.jpg', 800, 500),
            'back' => UploadedFile::fake()->image('back.jpg', 800, 500),
            'selfie' => UploadedFile::fake()->image('selfie.png', 600, 800),
            ...$over,
        ];
    }

    public function test_a_customer_submits_documents_that_stay_private(): void
    {
        $sara = $this->customerWithWallet();
        $h = $this->asUser($sara);

        $this->post('/api/v1/kyc', $this->form(['back' => null]), $h + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.details.back.0', 'أرفق صورة ظهر البطاقة الشخصية.');
        $this->post('/api/v1/kyc', $this->form(['birth_date' => now()->subYears(17)->toDateString()]), $h + ['Accept' => 'application/json'])
            ->assertStatus(422);
        // A script dressed up as a picture is refused by its content.
        $this->post('/api/v1/kyc', $this->form(['front' => UploadedFile::fake()->createWithContent('front.jpg', '<?php echo 1;')]), $h + ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->post('/api/v1/kyc', $this->form(), $h + ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->post('/api/v1/kyc', $this->form(), $h + ['Accept' => 'application/json'])
            ->assertStatus(409)->assertJsonPath('error.code', 'kyc_pending');

        $docs = KycDocument::all();
        $this->assertCount(3, $docs);
        foreach ($docs as $doc) {
            Storage::disk('local')->assertExists($doc->path);
            $this->assertStringStartsWith("kyc/{$sara->id}/", $doc->path);
            $this->assertStringNotContainsString('front', basename($doc->path)); // random names
        }
        // The ID number is encrypted at rest.
        $this->assertStringNotContainsString('01020304050', (string) \DB::table('kyc_submissions')->value('id_number'));
        $this->getJson('/api/v1/kyc', $h)->assertJsonPath('data.submission.status', 'pending')->assertJsonPath('data.level', 1);
    }

    public function test_compliance_reviews_views_are_audited_and_approval_raises_the_level(): void
    {
        $sara = $this->customerWithWallet();
        $this->post('/api/v1/kyc', $this->form(), $this->asUser($sara) + ['Accept' => 'application/json'])->assertCreated();
        $compliance = $this->userWithRole(RoleName::Compliance);
        $h = $this->asUser($compliance);

        $this->getJson('/api/v1/admin/kyc', $this->asUser($sara))->assertForbidden();
        $this->getJson('/api/v1/admin/kyc', $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();

        $list = $this->getJson('/api/v1/admin/kyc', $h)->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame('•••••••4050', $list->json('data.0.id_number'));
        $id = $list->json('data.0.id');

        $detail = $this->getJson("/api/v1/admin/kyc/$id", $h)->assertOk()->assertJsonPath('data.id_number', '01020304050');
        $doc = $detail->json('data.documents.0.id');
        $file = $this->get("/api/v1/admin/kyc/$id/documents/$doc", $h)->assertOk();
        $this->assertSame('no-store, private', $file->headers->get('Cache-Control'));
        $this->assertSame(['kyc.submission_viewed', 'kyc.document_viewed'], AuditLog::where('actor_id', $compliance->id)->orderBy('id')->pluck('action')->all());

        $this->postJson("/api/v1/admin/kyc/$id/approve", [], $h)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(2, $sara->fresh()->kyc_level);
        $this->getJson('/api/v1/wallet', $this->asUser($sara))->assertJsonPath('data.kyc.limits.daily_out_minor', config('bank.kyc.levels.2.daily_out_minor'));
    }

    public function test_one_identity_backs_one_account_and_rejection_gives_a_reason(): void
    {
        $sara = $this->customerWithWallet();
        $copy = $this->customerWithWallet();
        $compliance = $this->asUser($this->userWithRole(RoleName::Compliance));

        $this->post('/api/v1/kyc', $this->form(), $this->asUser($sara) + ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/v1/kyc', $this->form(['id_number' => '0102 0304 050']), $this->asUser($copy) + ['Accept' => 'application/json'])->assertStatus(422); // spaces aren't allowed
        $this->post('/api/v1/kyc', $this->form(), $this->asUser($copy) + ['Accept' => 'application/json'])->assertCreated();
        [$first, $second] = $this->getJson('/api/v1/admin/kyc', $compliance)->json('data');

        $this->postJson("/api/v1/admin/kyc/{$first['id']}/approve", [], $compliance)->assertOk();
        $this->postJson("/api/v1/admin/kyc/{$second['id']}/approve", [], $compliance)
            ->assertStatus(409)->assertJsonPath('error.code', 'identity_in_use');
        $this->postJson("/api/v1/admin/kyc/{$second['id']}/reject", ['reason' => 'الوثيقة مسجّلة لعميل آخر'], $compliance)
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->getJson('/api/v1/kyc', $this->asUser($copy))->assertJsonPath('data.submission.rejection_reason', 'الوثيقة مسجّلة لعميل آخر');
        $this->assertSame(1, $copy->fresh()->kyc_level);
    }
}
