<?php

namespace App\Filament\Resources\Submissions\Pages;

use App\Filament\Resources\Submissions\SubmissionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Closure;
use Filament\Notifications\Notification;

use Livewire\Attributes\Url;

class CreateSubmission extends CreateRecord
{
    #[Url]
    public ?string $ojs_base_url = null;

    protected static string $resource = SubmissionResource::class;

    public function mount(): void
    {
        parent::mount();
        if (empty($this->ojs_base_url)) {
            $this->ojs_base_url = request()->query('ojs_base_url');
        }
    }

    public function getMaxContentWidth(): \Filament\Support\Enums\Width|string|null
    {
        return \Filament\Support\Enums\Width::Full;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Form Submission')
                    ->columnSpanFull()
                    ->description('Lengkapi data pengajuan di bawah ini untuk memproses Letter of Acceptance (LOA)')
                    ->schema([
                        Hidden::make('user_id')
                            ->default(Auth::user()->id),

                        Select::make('journal_id')
                            ->label('Jurnal Target')
                            ->relationship(
                                name: 'journal',
                                titleAttribute: 'name',
                                modifyQueryUsing: function ($query, $livewire) {
                                    $filterUrl = $livewire->ojs_base_url;
                                    if (!empty($filterUrl)) {
                                        $defaultUrl = config('ojs.base_url');
                                        if ($filterUrl === 'default_env' || rtrim($filterUrl, '/') === rtrim($defaultUrl, '/')) {
                                            return $query->where(function ($q) use ($defaultUrl) {
                                                $q->whereNull('ojs_base_url')
                                                    ->orWhere('ojs_base_url', '')
                                                    ->orWhere('ojs_base_url', $defaultUrl)
                                                    ->orWhere('ojs_base_url', rtrim($defaultUrl, '/'));
                                            });
                                        }
                                        return $query->where('ojs_base_url', $filterUrl);
                                    }
                                    return $query;
                                }
                            )
                            ->required(),

                        Select::make('want_doi')
                            ->label('Request DOI')
                            ->placeholder('Pilih Opsi DOI')
                            ->options(function ($record) {
                                if ($record !== null && !empty($record->repository_identifier)) {
                                    return [
                                        ($record->want_doi ? 1 : 0) => $record->repository_identifier,
                                    ];
                                }
                                return [
                                    1 => 'Dengan DOI',
                                    0 => 'Tanpa DOI',
                                ];
                            })
                            ->default(fn($record) => $record !== null ? ($record->want_doi ? 1 : 0) : null)
                            ->helperText('Pilihan ini hanya sebagai permintaan dari author. Keputusan akhir mengenai pemberian DOI ditentukan oleh Admin pada saat proses approval.')
                            ->disabled(fn($record) => ($record !== null && !empty($record->repository_identifier)) || ($record !== null && !Auth::user()?->hasRole('super_admin') && $record->status === 'Approved'))
                            ->required(),

                        FileUpload::make('manuscript_file')
                            ->label('File Naskah PDF yang telah disesuaikan Template')
                            ->required()
                            ->acceptedFileTypes([
                                'application/pdf',
                            ])
                            ->maxSize(20480)
                            ->disk('public')
                            ->directory('manuscripts')
                            ->downloadable()
                            ->getUploadedFileNameForStorageUsing(
                                fn(\Livewire\Features\SupportFileUploads\TemporaryUploadedFile $file): string => \App\Support\FilenameSanitizer::fromUploadedFile($file)
                            )
                            ->rules([
                                function ($get) {
                                    return function (string $attribute, $value, Closure $fail) use ($get) {
                                        $journalId = $get('journal_id');
                                        if (!$journalId) {
                                            return;
                                        }

                                        $journal = \App\Models\Journal::find($journalId);
                                        if (!$journal) {
                                            return;
                                        }

                                        $filePath = null;
                                        if (is_object($value) && method_exists($value, 'getRealPath')) {
                                            $filePath = $value->getRealPath();
                                        } elseif (is_string($value)) {
                                            $filePath = storage_path('app/public/' . $value);
                                            if (!file_exists($filePath)) {
                                                $filePath = \Illuminate\Support\Facades\Storage::path($value);
                                            }
                                        }

                                        if (!$filePath || !file_exists($filePath)) {
                                            $fail('Berkas naskah tidak ditemukan.');
                                            return;
                                        }

                                        try {
                                            $parser = new \Smalot\PdfParser\Parser();
                                            $pdf = $parser->parseFile($filePath);
                                            $pages = $pdf->getPages();
                                            if (empty($pages)) {
                                                $fail('Berkas PDF kosong atau rusak.');
                                                return;
                                            }

                                            $firstPageText = $pages[0]->getText();
                                            if (empty($firstPageText)) {
                                                $fail('Teks naskah tidak dapat terbaca. Pastikan Anda mengunggah naskah digital (bukan hasil scan/foto) yang disalin ke template.');
                                                return;
                                            }

                                            $text = strtolower($firstPageText);
                                            $slug = strtolower($journal->slug);
                                            $name = strtolower($journal->name);

                                            $nameParts = explode(':', $journal->name);
                                            $firstWord = strtolower(trim($nameParts[0]));

                                            // 1. Pengecekan berbasis database identifier (Semua keyword harus ada / AND Logic)
                                            if (!empty($journal->identifier)) {
                                                $dbKeywords = array_map('trim', explode(',', $journal->identifier));
                                                $missingKeywords = [];

                                                foreach ($dbKeywords as $kw) {
                                                    if (!empty($kw) && !str_contains($text, strtolower($kw))) {
                                                        $missingKeywords[] = $kw;
                                                    }
                                                }

                                                if (!empty($missingKeywords)) {
                                                    $fail("Pastikan naskah artikel disesuaikan dengan template {$journal->name} yang sudah disediakan");
                                                }
                                            } else {
                                                // 2. Fallback jika identifier di database kosong (Cukup salah satu / OR Logic)
                                                $found = false;
                                                if (str_contains($text, $slug))
                                                    $found = true;
                                                if (str_contains($text, $name))
                                                    $found = true;
                                                if (str_contains($text, $firstWord))
                                                    $found = true;

                                                if (!$found) {
                                                    $fail("Pastikan naskah artikel disesuaikan dengan template {$journal->name} yang sudah disediakan");
                                                }
                                            }
                                        } catch (\Exception $e) {
                                            $fail('Gagal memeriksa format template naskah: ' . $e->getMessage());
                                        }
                                    };
                                }
                            ]),

                        TextInput::make('email')
                            ->label('Email Korespondensi (Penerima LOA)')
                            ->email()
                            ->required()
                            ->default(fn() => Auth::user()?->email)
                            ->placeholder('email@example.com'),

                        Checkbox::make('agreement')
                            ->label('LoA berlaku jika dilengkapi link dan PDF terbitan resmi. Dengan ini saya bersedia naskah saya ditarik apabila di kemudian hari terdapat kecurangan atau pelanggaran etika publikasi.')
                            ->accepted()
                            ->dehydrated(false)
                            ->required(),
                    ]),
            ])
            ->columns(1);
    }

    protected function getLoadingProtectionAttributes(): array
    {
        return [
            'wire:loading.attr' => 'disabled',
            'wire:loading.class' => 'opacity-50 cursor-wait pointer-events-none animate-pulse',
        ];
    }

    protected function getCreateFormAction(): \Filament\Actions\Action
    {
        return parent::getCreateFormAction()
            ->label('Submit')
            ->extraAttributes($this->getLoadingProtectionAttributes());
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();
        $data['user_id'] = $user->id;
        $data['status'] = 'Draft';
        $data['review_status'] = 'processing';

        return $data;
    }

    protected function afterCreate(): void
    {
        // Jalankan ekstraksi header ringan (Micro-AI Hal. 1: judul & jumlah penulis) sebelum pembayaran
        $this->record->extractHeaderInBackground();
    }

    protected function getRedirectUrl(): string
    {
        return static::$resource::getUrl('index');
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->info()
            ->icon('heroicon-o-information-circle')
            ->title('Pengajuan Berhasil Dikirim!')
            ->body('Naskah sedang dibaca judul & jumlah penulisnya di latar belakang. Setelah berstatus "Siap Bayar", Anda bisa langsung bayar satuan atau kolektif (bulk) melalui tombol "Proceed to Payment".')
            ->duration(10000);
    }
}
