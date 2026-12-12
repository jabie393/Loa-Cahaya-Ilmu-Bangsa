<!-- Announcement Modal for Submissions Page: System Update -->
<div x-data="{
    isOpen: false,
    dontShowAgain: false,
    storageKey: 'cib_announcement_seen_v2',
    init() {
        this.dontShowAgain = localStorage.getItem(this.storageKey) === 'true';
        if (!this.dontShowAgain) {
            setTimeout(() => {
                this.isOpen = true;
            }, 400);
        }
    },
    closeModal() {
        if (this.dontShowAgain) {
            localStorage.setItem(this.storageKey, 'true');
        } else {
            localStorage.removeItem(this.storageKey);
        }
        this.isOpen = false;
    }
}" @open-announcement-modal.window="
    isOpen = true;
    dontShowAgain = localStorage.getItem(storageKey) === 'true';
" @open-payment-announcement.window="
    isOpen = true;
    dontShowAgain = localStorage.getItem(storageKey) === 'true';
" x-show="isOpen" x-cloak
    class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-3 sm:p-5"
    style="padding-top: max(0.75rem, env(safe-area-inset-top)); padding-bottom: max(0.75rem, env(safe-area-inset-bottom));"
    role="dialog" aria-modal="true" aria-labelledby="modal-title">

    <!-- Backdrop with smooth blur and dark tint -->
    <div x-show="isOpen" x-transition:enter="transition ease-out duration-500"
        x-transition:enter-start="opacity-0 backdrop-blur-none" x-transition:enter-end="opacity-100 backdrop-blur-md"
        x-transition:leave="transition ease-in duration-300" x-transition:leave-start="opacity-100 backdrop-blur-md"
        x-transition:leave-end="opacity-0 backdrop-blur-none"
        class="fixed inset-0 bg-slate-900/60 transition-opacity dark:bg-slate-950/80" @click="closeModal()"></div>

    <!-- Modal Card Container (Clean, matte surface matching Filament UI) -->
    <div x-show="isOpen" x-transition:enter="transition ease-out duration-500"
        x-transition:enter-start="opacity-0 translate-y-8 scale-95"
        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-300"
        x-transition:leave-start="opacity-100 translate-y-0 scale-100"
        x-transition:leave-end="opacity-0 translate-y-8 scale-95"
        style="max-height: min(84dvh, 85vh);"
        class="relative w-full max-w-2xl sm:max-w-3xl flex flex-col transform overflow-hidden rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 px-3.5 py-3 sm:px-6 sm:py-4 text-left shadow-2xl transition-all my-auto">

        <!-- Header -->
        <div
            class="flex items-center justify-between border-b border-gray-100 dark:border-gray-800 pb-2.5 flex-shrink-0">
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-50 dark:bg-gray-800 text-blue-600 dark:text-blue-400 border border-blue-100 dark:border-gray-700">
                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                        stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" />
                    </svg>
                </div>
                <div>
                    <h3 id="modal-title"
                        class="text-base font-extrabold tracking-tight sm:text-lg md:text-xl text-gray-900 dark:text-white">
                        Pembaruan Sistem Terbaru
                    </h3>
                    <p
                        class="text-[10px] font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider mt-0.5">
                        Upload Naskah &rarr; Bayar QRIS &rarr; Review &amp; Ekstraksi Naskah &rarr; OJS &amp; LOA Terbit
                    </p>
                </div>
            </div>

            <!-- Close button -->
            <button type="button" @click="closeModal()"
                class="rounded-xl p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-600 focus:outline-none dark:text-gray-500 dark:hover:bg-gray-800 dark:hover:text-gray-300 transition-colors"
                aria-label="Tutup">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Body Content (Scrollable) -->
        <div class="flex-1 overflow-y-auto pr-1 py-3 custom-scrollbar scroll-smooth space-y-3">

            <!-- Highlight Box 1: Alur Baru Lebih Cepat -->
            <div
                class="p-3.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700/80 space-y-1.5">
                <div class="flex items-center gap-2 text-gray-900 dark:text-white font-bold text-xs sm:text-sm">
                    <div class="p-1.5 rounded-lg bg-blue-600 text-white shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                        </svg>
                    </div>
                    <span>1. Alur Baru Lebih Cepat: Upload Langsung Siap Bayar</span>
                </div>
                <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed pl-7 sm:pl-8">
                    Setelah klik <strong class="text-gray-900 dark:text-white">Submit</strong>, Anda langsung kembali ke daftar naskah dan sistem secara cepat
                    membaca judul &amp; jumlah penulis hingga berstatus <strong class="text-gray-900 dark:text-white">Siap Bayar</strong>. Tidak perlu menunggu
                    review selesai &mdash; langsung bayar via <strong class="text-gray-900 dark:text-white">QRIS Dinamis</strong> (seluruh M-Banking &amp; E-Wallet,
                    verifikasi otomatis tanpa unggah struk) baik satuan maupun <strong class="text-gray-900 dark:text-white">kolektif (Bulk QRIS)</strong>.
                </p>
            </div>

            <!-- Highlight Box 2: Review & Ekstraksi Naskah Pasca Pembayaran -->
            <div
                class="p-3.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700/80 space-y-1.5">
                <div class="flex items-center gap-2 text-gray-900 dark:text-white font-bold text-xs sm:text-sm">
                    <div class="p-1.5 rounded-lg bg-blue-600 text-white shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    <span>2. Review Naskah, LOA &amp; OJS Diproses Otomatis Setelah Lunas</span>
                </div>
                <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed pl-7 sm:pl-8">
                    Begitu pembayaran terverifikasi <strong class="text-gray-900 dark:text-white">Lunas</strong>, naskah Anda langsung diproses
                    <strong class="text-gray-900 dark:text-white">Review oleh Tim Reviewer &amp; Ekstraksi Metadata Lengkap</strong>, kemudian
                    <strong class="text-gray-900 dark:text-white">Email Hasil Review</strong> dikirim ke email korespondensi Anda (Jurnal Nasional) dan
                    dilanjutkan dengan penerbitan <strong class="text-gray-900 dark:text-white">LOA, Sertifikat, serta sinkronisasi OJS</strong> secara otomatis.
                </p>
            </div>

            <!-- Video Tutorial Notice (Pojok kanan atas) -->
            <div
                class="p-3.5 rounded-xl bg-blue-50/60 dark:bg-gray-800/40 border border-blue-200 dark:border-gray-700/80 flex items-center gap-3">
                <div
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-blue-600 text-white">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round"
                            d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </div>
                <div class="flex-1">
                    <h4 class="font-bold text-xs text-gray-900 dark:text-white uppercase tracking-wider mb-0.5">
                        Video Panduan &amp; Tutorial:
                    </h4>
                    <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed">
                        Untuk panduan lengkap pengajuan &amp; pembayaran dapat ditonton melalui <strong class="text-gray-900 dark:text-white">video tutorial</strong> pada tombol
                        <span
                            class="inline-flex items-center gap-1 font-semibold px-2 py-0.5 rounded-md bg-white dark:bg-gray-900 text-blue-600 dark:text-blue-400 border border-gray-200 dark:border-gray-700"><svg
                                class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg> Tutorial</span> di <strong class="text-gray-900 dark:text-white">pojok kanan atas sistem</strong>.
                    </p>
                </div>
            </div>

        </div>

        <!-- Footer / Interactive Actions -->
        <div
            class="flex flex-col sm:flex-row items-center justify-between gap-3 border-t border-gray-100 dark:border-gray-800 pt-3 flex-shrink-0">
            <div class="flex items-center gap-2 select-none text-xs text-gray-500 dark:text-gray-400">
                <input type="checkbox" id="cib-dont-show-announcement" x-model="dontShowAgain" @change="
                        if ($event.target.checked) {
                            localStorage.setItem(storageKey, 'true');
                        } else {
                            localStorage.removeItem(storageKey);
                        }
                    "
                    class="w-4 h-4 rounded border border-gray-300 dark:border-gray-600 text-blue-600 accent-blue-600 focus:ring-blue-500 dark:bg-gray-800 cursor-pointer">
                <label for="cib-dont-show-announcement" class="cursor-pointer font-medium select-none">
                    Jangan tampilkan pengumuman ini lagi
                </label>
            </div>

            <button type="button" @click="closeModal()"
                class="w-full sm:w-auto inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-700 px-5 py-2.5 text-xs font-semibold text-white shadow-sm focus:outline-none transition-colors cursor-pointer">
                <span>Saya Mengerti, Lanjutkan</span>
                <svg class="w-4 h-4 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                </svg>
            </button>
        </div>

    </div>
</div>

<!-- Essential Styles for FOUC and slim scrollbar -->
<style>
    [x-cloak] {
        display: none !important;
    }

    .custom-scrollbar::-webkit-scrollbar {
        width: 6px;
    }

    .custom-scrollbar::-webkit-scrollbar-track {
        background: transparent;
    }

    .custom-scrollbar::-webkit-scrollbar-thumb {
        background: rgba(148, 163, 184, 0.35);
        border-radius: 10px;
    }

    .custom-scrollbar::-webkit-scrollbar-thumb:hover {
        background: rgba(148, 163, 184, 0.55);
    }

    .dark .custom-scrollbar::-webkit-scrollbar-thumb {
        background: rgba(71, 85, 105, 0.5);
    }

    .dark .custom-scrollbar::-webkit-scrollbar-thumb:hover {
        background: rgba(100, 116, 139, 0.7);
    }
</style>
