<?php

namespace App\Filament\Resources\Submissions\Pages;

use App\Filament\Resources\Submissions\SubmissionResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditSubmission extends EditRecord
{
    protected static string $resource = SubmissionResource::class;

    protected bool $manuscriptFileChanged = false;

    protected function getLoadingProtectionAttributes(): array
    {
        return [
            'wire:loading.attr' => 'disabled',
            'wire:loading.class' => 'opacity-50 cursor-wait pointer-events-none animate-pulse',
        ];
    }

    protected function getHeaderActions(): array
    {
        if (Auth::user()?->hasRole('super_admin')) {
            return [
                DeleteAction::make()
                    ->extraAttributes($this->getLoadingProtectionAttributes()),
            ];
        }

        return [];
    }

    protected function getSaveFormAction(): Action
    {
        $action = parent::getSaveFormAction()
            ->extraAttributes($this->getLoadingProtectionAttributes());

        if (Auth::user()?->hasRole('ryu_dev')) {
            $action->label('Save & Sync');
        }

        return $action;
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()
            ->extraAttributes($this->getLoadingProtectionAttributes());
    }

    protected function getFormActions(): array
    {
        $actions = [
            $this->getSaveFormAction(),
        ];

        if ($this->record->status !== 'Approved' && $this->record->payment_status !== 'paid' && !in_array($this->record->review_status, ['processing', 'failed', 'rejected'])) {
            $actions[] = Action::make('bayar_qris')
                ->label('Proceed to Payment')
                ->icon('heroicon-o-credit-card')
                ->color('primary')
                ->extraAttributes($this->getLoadingProtectionAttributes())
                ->action(function () {
                    $pricingService = app(\App\Services\SubmissionPricingService::class);
                    if ($pricingService->getAuthorCount($this->record) > 30) {
                        Notification::make()
                            ->title('Jumlah Penulis Melebihi Batas')
                            ->body('Jumlah penulis pada naskah ini melebihi batas maksimal yang diizinkan (maksimal 30 author). Pembayaran tidak dapat diproses.')
                            ->danger()
                            ->persistent()
                            ->send();
                        return;
                    }
                    $this->save(shouldRedirect: false);
                    return redirect()->to(SubmissionResource::getUrl('payment', ['record' => $this->record]));
                });
        }

        $actions[] = $this->getCancelFormAction();

        return $actions;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $originalFile = $this->record->manuscript_file;
        $newFile = $data['manuscript_file'] ?? null;

        // Tandai jika ada berkas naskah baru yang diunggah atau diubah
        if (!empty($newFile) && $newFile !== $originalFile) {
            $disk = 'public';
            $targetPath = \App\Support\ManuscriptStorage::canonicalPath($this->record->id, $newFile);

            if ($newFile !== $targetPath) {
                if (\App\Support\ManuscriptStorage::moveSafely($newFile, $targetPath, $disk, true)) {
                    $this->manuscriptFileChanged = true;
                    $data['manuscript_file'] = $targetPath;
                } elseif (\Illuminate\Support\Facades\Storage::disk($disk)->exists($newFile)) {
                    $this->manuscriptFileChanged = true;
                    $data['manuscript_file'] = $newFile;
                } else {
                    // Jangan pernah menimpa path DB dengan file baru yang tidak ada di disk
                    $data['manuscript_file'] = $originalFile;
                }
            } else {
                $this->manuscriptFileChanged = true;
            }
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $fileChanged = $this->manuscriptFileChanged;
        $doiChanged = $this->record->wasChanged('want_doi');

        // Pastikan model di-refresh agar data terbaru dari database sinkron
        $this->record->refresh();

        // Jika file PDF diunggah ulang:
        // - Jika sudah bayar: jalankan full review + ekstraksi (otomatis lanjut terbit OJS & LOA)
        // - Jika belum bayar: cukup jalankan Micro-AI header Hal. 1 (hemat token, hitung ulang jumlah penulis)
        if ($fileChanged) {
            if ($this->record->payment_status === 'paid') {
                $this->record->processReviewInBackground();
            } else {
                $this->record->extractHeaderInBackground();
            }
        }

        // Jika opsi DOI atau file PDF diubah, expire transaksi pending agar QRIS baru menyesuaikan tarif terbaru
        if ($fileChanged || $doiChanged) {
            $this->record->payments()
                ->where('payment_status', 'pending')
                ->update([
                    'payment_status' => 'expired',
                    'transaction_status' => 'expire',
                ]);
        }

        // Khusus role ryu_dev: sinkronkan seluruh input ke OJS jika naskah sudah tersubmit
        if (Auth::user()?->hasRole('ryu_dev')) {
            if ($this->record->ojs_status === 'submitted' || !empty($this->record->ojs_submission_id)) {
                \App\Services\OjsSubmissionService::submitInBackground($this->record);
            }
        }
    }

    protected function getSavedNotification(): ?Notification
    {
        $isRyuDev = Auth::user()?->hasRole('ryu_dev');
        $isSubmitted = $this->record->ojs_status === 'submitted' || !empty($this->record->ojs_submission_id);

        if ($isRyuDev && $isSubmitted) {
            return Notification::make()
                ->success()
                ->title('Perubahan Disimpan & Disinkronkan ke OJS')
                ->body('Data pengajuan berhasil diperbarui dan sinkronisasi ke OJS sedang diproses di latar belakang.');
        }

        return Notification::make()
            ->success()
            ->title('Perubahan Disimpan')
            ->body($this->manuscriptFileChanged ? 'File naskah baru sedang diekstraksi di latar belakang.' : 'Data pengajuan berhasil diperbarui.');
    }

    protected function getRedirectUrl(): string
    {
        return static::$resource::getUrl('index');
    }
}

