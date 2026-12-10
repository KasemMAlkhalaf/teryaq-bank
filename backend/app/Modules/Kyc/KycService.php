<?php

namespace App\Modules\Kyc;

use App\Modules\Identity\Models\User;
use App\Modules\Kyc\Models\KycDocument;
use App\Modules\Kyc\Models\KycSubmission;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\FileSniffer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Identity review for KYC level 2.
 *
 * - The customer sends the ID type and number, name, birth date and photos
 *   (front, back for a national ID, and a selfie holding the document).
 * - Files are checked by content (libmagic), stored on the private disk
 *   under random names, never given a URL, and streamed only to staff with
 *   kyc.review — each view audited.
 * - The ID number is encrypted; an HMAC of it makes one identity back at
 *   most one approved account (unique index).
 */
class KycService
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * @param  array{id_type: string, id_number: string, full_name: string, birth_date: string}  $data
     * @param  array<string, UploadedFile>  $files  front, back?, selfie
     */
    public function submit(User $user, array $data, array $files): KycSubmission
    {
        if ((int) $user->kyc_level < 1) {
            throw new DomainException('kyc_level_1_required', 'أكّد رقم موبايلك أولاً.', 403);
        }
        if ((int) $user->kyc_level >= 2) {
            throw new DomainException('already_verified', 'هويتك موثّقة مسبقاً.', 409);
        }
        if (KycSubmission::where('user_id', $user->id)->where('status', 'pending')->exists()) {
            throw new DomainException('kyc_pending', 'لديك طلب توثيق قيد المراجعة.', 409);
        }

        $checked = [];
        foreach ($files as $kind => $file) {
            [$mime, $ext] = FileSniffer::assert($file, FileSniffer::IMAGES + ['application/pdf' => 'pdf'], $kind, 'الملف يجب أن يكون صورة (JPG أو PNG أو WEBP) أو PDF.');
            $checked[$kind] = [$file, $mime, $ext];
        }

        $disk = Storage::disk(config('bank.kyc_documents.disk'));
        $stored = [];

        try {
            return DB::transaction(function () use ($user, $data, $checked, $disk, &$stored) {
                $submission = new KycSubmission;
                $submission->forceFill([
                    'user_id' => $user->id,
                    'level' => 2,
                    'status' => 'pending',
                    'id_type' => $data['id_type'],
                    'id_number' => $data['id_number'],
                    'id_number_hash' => self::identityHash($data['id_type'], $data['id_number']),
                    'full_name' => $data['full_name'],
                    'birth_date' => $data['birth_date'],
                ])->save();

                foreach ($checked as $kind => [$file, $mime, $ext]) {
                    $path = "kyc/{$user->id}/{$submission->id}/".Str::random(32).".$ext";
                    $disk->put($path, $file->get());
                    $stored[] = $path;
                    (new KycDocument)->forceFill([
                        'submission_id' => $submission->id,
                        'kind' => $kind,
                        'path' => $path,
                        'mime' => $mime,
                        'size' => $file->getSize(),
                        'sha256' => hash_file('sha256', $file->getRealPath()),
                    ])->save();
                }
                $this->audit->record('kyc.submitted', $submission, ['id_type' => $data['id_type']], $user);

                return $submission;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                $disk->delete($path); // no orphan files when the database refused
            }
            throw $e;
        }
    }

    public function approve(User $actor, KycSubmission $submission): KycSubmission
    {
        $this->assertPending($submission);
        $taken = KycSubmission::where('id_number_hash', $submission->id_number_hash)->where('status', 'approved')->exists();
        if ($taken) {
            throw new DomainException('identity_in_use', 'هذه الوثيقة موثّقة على حساب آخر.', 409);
        }

        return DB::transaction(function () use ($actor, $submission) {
            $submission->forceFill(['status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();
            $user = $submission->user;
            $user->forceFill(['kyc_level' => max(2, (int) $user->kyc_level)])->save();
            $this->audit->record('kyc.approved', $submission, ['user_id' => $user->id, 'level' => 2], $actor);

            return $submission;
        });
    }

    public function reject(User $actor, KycSubmission $submission, string $reason): KycSubmission
    {
        $this->assertPending($submission);
        $submission->forceFill(['status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'rejection_reason' => $reason])->save();
        $this->audit->record('kyc.rejected', $submission, ['reason' => $reason], $actor);

        return $submission;
    }

    /** Streams one document to a reviewer, and records that they looked. */
    public function stream(User $actor, KycDocument $document): StreamedResponse
    {
        $this->audit->record('kyc.document_viewed', $document->submission, ['document' => $document->kind], $actor);

        return Storage::disk(config('bank.kyc_documents.disk'))->response($document->path, "{$document->kind}.".pathinfo($document->path, PATHINFO_EXTENSION), [
            'Content-Type' => $document->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function identityHash(string $type, string $number): string
    {
        return hash_hmac('sha256', $type.'|'.preg_replace('/\s+/', '', $number), (string) config('app.key'));
    }

    private function assertPending(KycSubmission $submission): void
    {
        if ($submission->status !== 'pending') {
            throw new DomainException('kyc_closed', 'تمت مراجعة هذا الطلب مسبقاً.', 409);
        }
    }
}
