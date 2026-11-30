<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowLeft,
    Camera,
    Check,
    CheckCircle2,
    ChevronDown,
    Download,
    FileSpreadsheet,
    FileUp,
    ImageIcon,
    Loader2,
    Plus,
    RefreshCw,
    Search,
    Sparkles,
    Trash2,
    UploadCloud,
    X,
} from '@lucide/vue';
import { onClickOutside } from '@vueuse/core';
import { computed, nextTick, ref } from 'vue';
import { toast } from 'vue-sonner';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SearchableCityMultiSelect, {
    type CityOption,
} from '@/components/SearchableCityMultiSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatRupiah } from '@/lib/format';
import {
    type OcrProgress,
    type ScannedVoucherRow,
    scanVoucherImage,
} from '@/lib/voucherOcr';
import {
    cleanDigits,
    formatHrn,
    formatSerialNumber,
    handleFormattedInput,
} from '@/lib/voucherFormat';
import type { ProductCatalogOption } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/admin/dashboard' },
            { title: 'Voucher', href: '/admin/vouchers' },
            { title: 'Bulk Import', href: '/admin/vouchers/bulk' },
        ],
    },
});

interface LatestBatchData {
    id: string;
    status: string;
    total: number;
    processed: number;
    stored: number;
    skipped: number;
    failed: number;
    errors: Array<{ row: number; serial_number: string; reason: string }>;
    finished_at?: string;
}

const props = defineProps<{
    is_super_admin?: boolean;
    cities?: CityOption[];
    latest_batch?: LatestBatchData | null;
    products?: ProductCatalogOption[];
}>();

const activeTab = ref<'photo' | 'csv'>('photo');

// -----------------------------------------------------------------------------
// Shared Katalog Paket Dropdown (Wajib Diisi)
// -----------------------------------------------------------------------------
const selectedProductId = ref<number | null>(null);
const isCatalogSelectOpen = ref(false);
const catalogSelectRef = ref<HTMLElement | null>(null);
const catalogSearchInputRef = ref<HTMLInputElement | null>(null);
const catalogSearchQuery = ref('');

onClickOutside(catalogSelectRef, () => {
    isCatalogSelectOpen.value = false;
});

function toggleCatalogSelect(): void {
    isCatalogSelectOpen.value = !isCatalogSelectOpen.value;
    if (isCatalogSelectOpen.value) {
        catalogSearchQuery.value = '';
        nextTick(() => {
            catalogSearchInputRef.value?.focus();
        });
    }
}

const filteredCatalogProducts = computed(() => {
    const q = catalogSearchQuery.value.trim().toLowerCase();
    if (!q) return props.products || [];
    return (props.products || []).filter((p) => {
        return (
            p.name.toLowerCase().includes(q) ||
            (p.quota_description || '').toLowerCase().includes(q)
        );
    });
});

const selectedProduct = computed(() => {
    if (selectedProductId.value === null) return null;
    return (props.products || []).find((p) => p.id === selectedProductId.value) ?? null;
});

function selectProduct(product: ProductCatalogOption): void {
    selectedProductId.value = product.id;
    isCatalogSelectOpen.value = false;
}

// -----------------------------------------------------------------------------
// Photo OCR State & Handlers
// -----------------------------------------------------------------------------
const photoFile = ref<File | null>(null);
const photoPreviewUrl = ref<string | null>(null);
const isScanning = ref(false);
const autoContrast = ref<boolean>(true);
const scanProgress = ref<OcrProgress>({ status: '', progress: 0 });
const scannedRows = ref<ScannedVoucherRow[]>([]);
const selectedCityIds = ref<number[]>([]);

// Download Template Modal
const showDownloadTemplateDialog = ref(false);

function triggerTemplateDownload(): void {
    const csv = 'serial_number,hrn\n300338120354,71125613431848001\n300338120355,71125613431848002\n';
    const blob = new Blob([csv], { type: 'text/csv' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = 'template-import-voucher.csv';
    link.click();
    URL.revokeObjectURL(url);
    showDownloadTemplateDialog.value = false;
    toast.success('Template CSV berhasil diunduh.');
}

// Submit Progress & Result Modal
const showSubmitModal = ref(false);
const submitStatus = ref<'processing' | 'success' | 'error'>('processing');
const submitErrorMessage = ref('');
const submitSuccessCount = ref(0);

function onPhotoSelected(event: Event): void {
    const target = event.target as HTMLInputElement;
    const file = target.files?.[0];
    if (!file) return;

    photoFile.value = file;
    photoPreviewUrl.value = URL.createObjectURL(file);
    startOcrScan(file);
}

function getXsrfToken(): string {
    const match = document.cookie.match(new RegExp('(^|;\\s*)(?:XSRF-TOKEN)=([^;]*)'));
    return match ? decodeURIComponent(match[2]) : '';
}

function getCsrfToken(): string {
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
        const content = meta.getAttribute('content');
        if (content) return content;
    }
    return getXsrfToken();
}

function scanPhotoWithServerOcr(
    file: File,
    onProgress: (p: OcrProgress) => void,
): Promise<{ vouchers: ScannedVoucherRow[]; raw_texts?: string[] }> {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/admin/vouchers/scan-photo');
        xhr.responseType = 'json';

        const token = getXsrfToken();
        if (token) {
            xhr.setRequestHeader('X-XSRF-TOKEN', token);
        }
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.onprogress = (e) => {
            if (e.lengthComputable) {
                const pct = 0.1 + (e.loaded / e.total) * 0.4;
                onProgress({
                    status: 'Mengunggah foto voucher ke server OCR...',
                    progress: Math.min(pct, 0.5),
                });
            }
        };

        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                const res = xhr.response;
                if (res && res.success) {
                    resolve({
                        vouchers: res.vouchers || [],
                        raw_texts: res.raw_texts || [],
                    });
                } else {
                    reject(new Error(res?.message || 'Gagal memproses gambar pada server OCR.'));
                }
            } else {
                const errDetail = xhr.response?.message || `Server OCR error (HTTP ${xhr.status})`;
                reject(new Error(errDetail));
            }
        };

        xhr.onerror = () => {
            reject(new Error('Koneksi jaringan ke endpoint OCR gagal.'));
        };

        xhr.onreadystatechange = () => {
            if (xhr.readyState === XMLHttpRequest.LOADING) {
                onProgress({
                    status: 'Memindai angka & nomor seri dengan RapidOCR...',
                    progress: 0.8,
                });
            }
        };

        const formData = new FormData();
        formData.append('image', file);
        onProgress({ status: 'Mempersiapkan pengunggahan...', progress: 0.1 });
        xhr.send(formData);
    });
}

async function startOcrScan(file: File): Promise<void> {
    isScanning.value = true;
    scanProgress.value = { status: 'Memulai OCR server...', progress: 0.05 };

    try {
        const serverResult = await scanPhotoWithServerOcr(file, (p) => {
            scanProgress.value = p;
        });

        scannedRows.value = serverResult.vouchers.map((r) => {
            let serial = cleanDigits(r.serial_number);
            if (serial.length > 12) {
                serial = serial.slice(0, 12);
            }
            return {
                ...r,
                serial_number: formatSerialNumber(serial),
                hrn: formatHrn(r.hrn),
            };
        });

        scanProgress.value = { status: 'Selesai!', progress: 1 };

        if (scannedRows.value.length > 0) {
            toast.success(`Berhasil mendeteksi ${scannedRows.value.length} voucher dengan RapidOCR!`);
        } else {
            toast.warning('Tidak ada voucher yang terdeteksi secara otomatis. Silakan periksa ketajaman foto atau tambah voucher manual.');
        }
    } catch (serverErr) {
        console.warn('Server OCR failed or unavailable, falling back to local Tesseract:', serverErr);
        toast.info('Layanan OCR server tidak merespon, beralih ke scanner browser lokal...');

        try {
            const rows = await scanVoucherImage(
                file,
                (p) => {
                    scanProgress.value = p;
                },
                {
                    autoContrast: autoContrast.value,
                    scaleIfNeeded: true,
                },
            );

            scannedRows.value = rows.map((r) => {
                let serial = cleanDigits(r.serial_number);
                if (serial.length > 12) {
                    serial = serial.slice(0, 12);
                }
                return {
                    ...r,
                    serial_number: formatSerialNumber(serial),
                    hrn: formatHrn(r.hrn),
                };
            });

            if (scannedRows.value.length > 0) {
                toast.success(`Berhasil mendeteksi ${scannedRows.value.length} voucher dari foto!`);
            } else {
                toast.warning('Tidak ada voucher yang terdeteksi secara otomatis. Silakan periksa ketajaman foto atau tambah voucher manual.');
            }
        } catch (localErr) {
            console.error('All OCR attempts failed:', localErr);
            toast.error('Gagal memindai foto voucher. Pastikan gambar jelas dan tidak buram.');
        }
    } finally {
        isScanning.value = false;
    }
}

function reScan(): void {
    if (photoFile.value) {
        startOcrScan(photoFile.value);
    }
}

function addManualRow(): void {
    scannedRows.value.push({
        id: `manual-${Date.now()}`,
        serial_number: '',
        hrn: '',
        serial_status: 'warning',
        hrn_status: 'warning',
    });
}

function onSerialInput(row: ScannedVoucherRow, event: Event): void {
    handleFormattedInput(event, formatSerialNumber, (val) => {
        let clean = cleanDigits(val);
        if (clean.length > 12) {
            clean = clean.slice(0, 12);
        }
        row.serial_number = formatSerialNumber(clean);
    });
}

function onHrnInput(row: ScannedVoucherRow, event: Event): void {
    handleFormattedInput(event, formatHrn, (val) => {
        row.hrn = val;
    });
}

function removeRow(index: number): void {
    scannedRows.value.splice(index, 1);
}

function clearAllScanned(): void {
    scannedRows.value = [];
    photoFile.value = null;
    if (photoPreviewUrl.value) {
        URL.revokeObjectURL(photoPreviewUrl.value);
        photoPreviewUrl.value = null;
    }
}

const validVouchersCount = computed(() => {
    return scannedRows.value.filter(
        (r) =>
            cleanDigits(r.serial_number).length === 12 &&
            cleanDigits(r.hrn).length >= 14,
    ).length;
});

const incompleteVouchersCount = computed(() => {
    return scannedRows.value.length - validVouchersCount.value;
});

const isPhotoSubmitValid = computed(() => {
    return (
        selectedProductId.value !== null &&
        scannedRows.value.length > 0 &&
        scannedRows.value.every(
            (r) =>
                cleanDigits(r.serial_number).length === 12 &&
                cleanDigits(r.hrn).length >= 14,
        )
    );
});

const isSubmitting = ref(false);

const submitBatchProgress = ref({
    total: 0,
    processed: 0,
    stored: 0,
    skipped: 0,
    failed: 0,
});
const activeBatchId = ref<string | null>(null);
let pollIntervalTimer: ReturnType<typeof setInterval> | null = null;

function clearBatchPolling(): void {
    if (pollIntervalTimer) {
        clearInterval(pollIntervalTimer);
        pollIntervalTimer = null;
    }
}

async function pollBatchStatus(batchId: string): Promise<void> {
    clearBatchPolling();

    const checkStatus = async () => {
        try {
            const res = await fetch(`/admin/vouchers/batch/${batchId}`, {
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
            });
            if (!res.ok) return;

            const data = await res.json();
            submitBatchProgress.value = {
                total: data.total || 0,
                processed: data.processed || 0,
                stored: data.stored || 0,
                skipped: data.skipped || 0,
                failed: data.failed || 0,
            };

            if (data.status === 'completed') {
                clearBatchPolling();

                const errors: Array<{ row: number; serial_number: string; reason: string }> = data.errors || [];
                if (errors.length > 0) {
                    submitStatus.value = 'error';

                    const errList = errors.map((e) => `• No Seri ${cleanDigits(e.serial_number)}: ${e.reason}`).join('\n');
                    if (data.stored === 0) {
                        submitErrorMessage.value = `Semua voucher (${data.total}) gagal disimpan ke inventori:\n\n${errList}`;
                    } else {
                        submitErrorMessage.value = `${data.stored} voucher berhasil disimpan, namun ${errors.length} voucher bermasalah:\n\n${errList}`;
                    }

                    const errorMap = new Map<string, string>();
                    errors.forEach((e) => {
                        errorMap.set(cleanDigits(e.serial_number), e.reason);
                    });

                    scannedRows.value = scannedRows.value
                        .filter((r) => errorMap.has(cleanDigits(r.serial_number)))
                        .map((r) => {
                            const serial = cleanDigits(r.serial_number);
                            const reason = errorMap.get(serial) || 'Ditolak sistem';
                            return {
                                ...r,
                                check_result: {
                                    is_valid: false,
                                    status_code: -1,
                                    status_message: reason,
                                    serial_number: serial,
                                },
                            };
                        });

                    toast.error(`Import selesai: ${data.stored} berhasil, ${errors.length} voucher bermasalah.`);
                } else {
                    submitStatus.value = 'success';
                    submitSuccessCount.value = data.stored || data.total;
                    clearAllScanned();
                    toast.success(`Semua ${data.stored} voucher berhasil disimpan ke inventori.`);
                }
            }
        } catch (err) {
            console.error('Batch polling error:', err);
        }
    };

    await checkStatus();
    if (submitStatus.value === 'processing') {
        pollIntervalTimer = setInterval(checkStatus, 800);
    }
}

function parseFriendlyError(errors: Record<string, any>): string {
    const messages: string[] = [];
    if (!errors || typeof errors !== 'object') {
        return 'Terjadi kesalahan validasi saat menyimpan data voucher.';
    }
    for (const key of Object.keys(errors)) {
        const val = errors[key];
        if (typeof val === 'string') {
            messages.push(val);
        } else if (Array.isArray(val)) {
            val.forEach((item) => {
                if (typeof item === 'string') {
                    messages.push(item);
                } else if (typeof item === 'object' && item !== null) {
                    messages.push(JSON.stringify(item));
                }
            });
        } else if (typeof val === 'object' && val !== null) {
            messages.push(JSON.stringify(val));
        }
    }
    return messages.join('\n') || 'Terjadi kesalahan validasi saat menyimpan data voucher.';
}

async function submitPhotoRows(): Promise<void> {
    if (!selectedProductId.value) {
        showSubmitModal.value = true;
        submitStatus.value = 'error';
        submitErrorMessage.value = 'Katalog paket wajib dipilih sebelum memulai import.';
        return;
    }

    if (props.is_super_admin && selectedCityIds.value.length === 0) {
        showSubmitModal.value = true;
        submitStatus.value = 'error';
        submitErrorMessage.value = 'Wilayah berlaku wajib dipilih minimal satu kabupaten/kota sebelum memulai import.';
        return;
    }

    const preparedRows = scannedRows.value.map((r) => {
        let serial = cleanDigits(r.serial_number);
        if (serial.length > 12) {
            serial = serial.slice(0, 12);
        }
        return {
            serial_number: serial,
            hrn: cleanDigits(r.hrn),
        };
    });

    showSubmitModal.value = true;
    submitStatus.value = 'processing';
    submitErrorMessage.value = '';
    submitSuccessCount.value = 0;
    submitBatchProgress.value = {
        total: preparedRows.length,
        processed: 0,
        stored: 0,
        skipped: 0,
        failed: 0,
    };
    isSubmitting.value = true;

    try {
        const response = await fetch('/admin/vouchers/bulk', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            body: JSON.stringify({
                product_id: selectedProductId.value,
                rows: preparedRows,
                city_ids: selectedCityIds.value,
            }),
        });

        if (!response.ok) {
            const errData = await response.json().catch(() => null);
            submitStatus.value = 'error';
            submitErrorMessage.value = errData?.message || parseFriendlyError(errData?.errors || {}) || `HTTP ${response.status}`;
            return;
        }

        const data = await response.json();
        if (data.batch_id) {
            activeBatchId.value = data.batch_id;
            await pollBatchStatus(data.batch_id);
        } else {
            submitStatus.value = 'success';
            submitSuccessCount.value = preparedRows.length;
            clearAllScanned();
        }
    } catch (e: any) {
        submitStatus.value = 'error';
        submitErrorMessage.value = e?.message || 'Gagal mengirim data voucher ke server.';
    } finally {
        isSubmitting.value = false;
    }
}

// -----------------------------------------------------------------------------
// CSV Form State & Handlers
// -----------------------------------------------------------------------------
const csvForm = useForm<{
    file: File | null;
    city_ids: number[];
}>({
    file: null,
    city_ids: [],
});

function onCsvChange(event: Event): void {
    const target = event.target as HTMLInputElement;
    csvForm.file = target.files?.[0] ?? null;
}

async function submitCsv(): Promise<void> {
    if (!selectedProductId.value) {
        toast.error('Katalog paket wajib dipilih.');
        return;
    }

    if (props.is_super_admin && selectedCityIds.value.length === 0) {
        toast.error('Wilayah berlaku wajib dipilih minimal satu kabupaten/kota.');
        return;
    }

    if (!csvForm.file) {
        toast.error('Pilih berkas CSV terlebih dahulu.');
        return;
    }

    showSubmitModal.value = true;
    submitStatus.value = 'processing';
    submitErrorMessage.value = '';
    submitSuccessCount.value = 0;
    submitBatchProgress.value = {
        total: 0,
        processed: 0,
        stored: 0,
        skipped: 0,
        failed: 0,
    };

    const formData = new FormData();
    formData.append('product_id', String(selectedProductId.value));
    formData.append('file', csvForm.file);
    selectedCityIds.value.forEach((id) => formData.append('city_ids[]', String(id)));

    try {
        const response = await fetch('/admin/vouchers/bulk', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            body: formData,
        });

        if (!response.ok) {
            const errData = await response.json().catch(() => null);
            submitStatus.value = 'error';
            submitErrorMessage.value = errData?.message || parseFriendlyError(errData?.errors || {}) || `HTTP ${response.status}`;
            return;
        }

        const data = await response.json();
        if (data.batch_id) {
            activeBatchId.value = data.batch_id;
            await pollBatchStatus(data.batch_id);
        } else {
            submitStatus.value = 'success';
            submitSuccessCount.value = data.count || 0;
            csvForm.reset();
        }
    } catch (e: any) {
        submitStatus.value = 'error';
        submitErrorMessage.value = e?.message || 'Gagal mengunggah berkas CSV.';
    }
}

function goToVoucherIndex(): void {
    clearBatchPolling();
    showSubmitModal.value = false;
    router.visit('/admin/vouchers');
}

function resetAndUploadMore(): void {
    clearBatchPolling();
    showSubmitModal.value = false;
    clearAllScanned();
    csvForm.reset();
}
</script>

<template>
    <div class="flex h-full flex-1 flex-col gap-4 p-4">
        <!-- Header & Back Button -->
        <div class="flex items-center gap-3">
            <Button variant="ghost" size="icon-sm" as-child>
                <a href="/admin/vouchers" aria-label="Kembali">
                    <ArrowLeft class="size-4" />
                </a>
            </Button>
            <Heading
                title="Bulk Import Voucher"
                description="Pilih katalog paket yang tersedia, lalu scan foto fisik voucher atau unggah file CSV."
            />
        </div>

        <!-- Alert Riwayat Batch Terakhir yang Memiliki Error -->
        <div
            v-if="props.latest_batch && props.latest_batch.errors && props.latest_batch.errors.length > 0"
            class="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-900 dark:text-amber-200"
        >
            <div class="flex items-start gap-2">
                <AlertCircle class="size-4 text-amber-600 mt-0.5 shrink-0" />
                <div class="flex-1 space-y-1">
                    <div class="font-semibold">
                        Pemberitahuan Import Terakhir: {{ props.latest_batch.stored }} Berhasil, {{ props.latest_batch.errors.length }} Gagal / Ditolak
                    </div>
                    <div class="max-h-24 overflow-y-auto rounded border bg-background/50 p-2 font-mono text-[11px] whitespace-pre-wrap">
                        <div v-for="err in props.latest_batch.errors" :key="err.serial_number">
                            • No Seri {{ cleanDigits(err.serial_number) }}: {{ err.reason }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Katalog Paket Selector (Wajib untuk Scan Foto maupun CSV) -->
        <div class="rounded-xl border bg-card p-4 space-y-3">
            <div class="grid gap-2">
                <Label for="bulk_catalog_select" class="text-xs font-medium">
                    Katalog Paket <span class="text-destructive">*</span>
                </Label>
                <div ref="catalogSelectRef" class="relative">
                    <button
                        id="bulk_catalog_select"
                        type="button"
                        class="border-input focus-visible:border-ring focus-visible:ring-ring/50 flex h-9 w-full min-w-0 items-center justify-between gap-2 rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs transition-colors focus-visible:ring-[3px] focus-visible:outline-none"
                        @click="toggleCatalogSelect"
                    >
                        <span
                            class="min-w-0 truncate text-left"
                            :class="{ 'text-muted-foreground': !selectedProduct }"
                        >
                            {{
                                selectedProduct
                                    ? `${selectedProduct.name} — ${formatRupiah(selectedProduct.sell_price ?? 0)}`
                                    : 'Pilih katalog paket yang tersedia...'
                            }}
                        </span>
                        <ChevronDown
                            class="size-4 shrink-0 opacity-50 transition-transform"
                            :class="{ 'rotate-180': isCatalogSelectOpen }"
                        />
                    </button>

                    <div
                        v-if="isCatalogSelectOpen"
                        class="bg-popover text-popover-foreground absolute z-50 mt-1 max-h-72 w-full rounded-md border shadow-md outline-none animate-in fade-in-0 zoom-in-95"
                    >
                        <div class="border-b p-2">
                            <div class="relative flex items-center">
                                <Search class="text-muted-foreground absolute left-2.5 size-4" />
                                <input
                                    ref="catalogSearchInputRef"
                                    v-model="catalogSearchQuery"
                                    type="text"
                                    placeholder="Cari nama paket atau kuota..."
                                    class="border-input bg-background focus:ring-ring h-8 w-full rounded-md border pl-8 pr-7 text-xs focus:ring-1 focus:outline-none"
                                />
                                <button
                                    v-if="catalogSearchQuery"
                                    type="button"
                                    class="text-muted-foreground hover:text-foreground absolute right-2"
                                    @click="catalogSearchQuery = ''"
                                >
                                    <X class="size-3.5" />
                                </button>
                            </div>
                        </div>

                        <div class="max-h-56 overflow-y-auto p-1 text-sm">
                            <div
                                v-if="filteredCatalogProducts.length === 0"
                                class="py-4 text-center text-xs text-muted-foreground"
                            >
                                {{
                                    (props.products || []).length === 0
                                        ? 'Belum ada katalog paket aktif. Hubungi Super Admin untuk menambahkan katalog.'
                                        : `Tidak ada paket yang cocok dengan "${catalogSearchQuery}"`
                                }}
                            </div>
                            <button
                                v-for="product in filteredCatalogProducts"
                                :key="product.id"
                                type="button"
                                class="hover:bg-accent hover:text-accent-foreground flex w-full min-w-0 cursor-pointer items-center justify-between gap-2 rounded-sm px-2.5 py-2 text-left text-sm"
                                @click="selectProduct(product)"
                            >
                                <div class="min-w-0 flex-1">
                                    <div class="truncate font-medium">
                                        {{ product.name }}
                                    </div>
                                    <div class="truncate text-xs text-muted-foreground">
                                        {{ product.quota_description }}
                                        <span v-if="product.validity_days">
                                            • {{ product.validity_days }} hari
                                        </span>
                                        • {{ formatRupiah(product.sell_price ?? 0) }}
                                    </div>
                                </div>
                                <Check
                                    v-if="selectedProductId === product.id"
                                    class="size-4 shrink-0 text-primary"
                                />
                            </button>
                        </div>
                    </div>
                </div>
                <p class="text-[11px] text-muted-foreground">
                    Nama, deskripsi, dan harga seluruh voucher yang diimpor akan mengacu otomatis pada katalog paket yang dipilih.
                </p>
            </div>

            <div
                v-if="selectedProduct"
                class="rounded-lg border bg-muted/40 p-3 text-xs space-y-1"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold text-foreground">{{ selectedProduct.name }}</span>
                    <span class="font-semibold text-emerald-600 dark:text-emerald-400">
                        {{ formatRupiah(selectedProduct.sell_price ?? 0) }}
                    </span>
                </div>
                <p class="text-muted-foreground">
                    {{ selectedProduct.quota_description }}
                    <span v-if="selectedProduct.validity_days">
                        ({{ selectedProduct.validity_days }} hari)
                    </span>
                </p>
            </div>

            <!-- Super Admin: Wilayah Berlaku -->
            <div v-if="props.is_super_admin" class="grid gap-2 pt-1">
                <Label class="text-xs font-medium">Wilayah Berlaku <span class="text-destructive">*</span></Label>
                <SearchableCityMultiSelect
                    v-model="selectedCityIds"
                    :cities="props.cities || []"
                    placeholder="Pilih wilayah kabupaten/kota berlaku..."
                />
                <p class="text-[11px] text-muted-foreground">
                    Wajib memilih minimal satu kabupaten/kota. Wilayah yang dipilih akan diterapkan ke seluruh voucher pada batch ini.
                </p>
            </div>
        </div>

        <!-- Mode Navigation Tabs -->
        <div class="flex items-center gap-2 border-b pb-2">
            <Button
                type="button"
                :variant="activeTab === 'photo' ? 'default' : 'ghost'"
                size="sm"
                class="gap-2 font-medium"
                @click="activeTab = 'photo'"
            >
                <Camera class="size-4" />
                Scan Foto Voucher
            </Button>
            <Button
                type="button"
                :variant="activeTab === 'csv' ? 'default' : 'ghost'"
                size="sm"
                class="gap-2 font-medium"
                @click="activeTab = 'csv'"
            >
                <FileSpreadsheet class="size-4" />
                Unggah File CSV
            </Button>
        </div>

        <!-- =================================================================== -->
        <!-- TAB 1: SCAN FOTO VOUCHER (OCR) -->
        <!-- =================================================================== -->
        <div v-if="activeTab === 'photo'" class="space-y-6">
            <!-- Dropzone / Upload Box -->
            <div
                v-if="!photoPreviewUrl"
                class="relative flex flex-col items-center justify-center rounded-xl border-2 border-dashed border-muted-foreground/30 bg-muted/10 p-8 text-center transition-all hover:bg-muted/20"
            >
                <input
                    id="voucher-photo-input"
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="absolute inset-0 cursor-pointer opacity-0"
                    @change="onPhotoSelected"
                />
                <div class="mb-4 flex size-14 items-center justify-center rounded-full bg-primary/10 text-primary">
                    <Camera class="size-7" />
                </div>
                <h3 class="text-base font-semibold">
                    Ambil Foto atau Pilih Gambar Lembaran Voucher
                </h3>
                <p class="mt-1 max-w-md text-xs text-muted-foreground">
                    Format didukung: JPG, PNG, WEBP. Sistem akan otomatis mendeteksi baris
                    <strong>No Seri (12 digit)</strong> dan <strong>Kode Voucher HRN</strong> di area garukan.
                </p>
                <Button type="button" variant="outline" size="sm" class="mt-4 gap-2 pointer-events-none">
                    <ImageIcon class="size-4" />
                    Pilih File Gambar
                </Button>
            </div>

            <!-- Preview & Scanning Progress Section -->
            <div v-else class="space-y-4">
                <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 rounded-xl border bg-card p-4">
                    <div class="flex items-center gap-3">
                        <img
                            :src="photoPreviewUrl"
                            alt="Preview Voucher"
                            class="size-16 rounded-lg object-cover border shadow-2xs"
                        />
                        <div>
                            <p class="text-sm font-semibold truncate max-w-xs">
                                {{ photoFile?.name || 'Foto Voucher' }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                Ukuran: {{ ((photoFile?.size || 0) / 1024).toFixed(1) }} KB
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <label class="flex items-center gap-1.5 text-xs text-muted-foreground cursor-pointer select-none border rounded-lg px-2.5 py-1.5 bg-background hover:bg-muted/50">
                            <input
                                v-model="autoContrast"
                                type="checkbox"
                                class="rounded border-input text-primary focus:ring-primary size-3.5"
                                :disabled="isScanning"
                            />
                            <Sparkles class="size-3.5 text-amber-500" />
                            <span>Auto-Enhance Kontras</span>
                        </label>

                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="isScanning"
                            class="gap-1.5"
                            @click="reScan"
                        >
                            <RefreshCw class="size-3.5" :class="isScanning ? 'animate-spin' : ''" />
                            Scan Ulang
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            :disabled="isScanning"
                            class="text-destructive hover:text-destructive"
                            @click="clearAllScanned"
                        >
                            Ganti Foto
                        </Button>
                    </div>
                </div>

                <!-- Scanning Progress Indicator -->
                <div v-if="isScanning" class="rounded-xl border border-primary/20 bg-primary/5 p-4 space-y-2">
                    <div class="flex items-center justify-between text-xs font-medium">
                        <span class="flex items-center gap-2 text-primary">
                            <Loader2 class="size-4 animate-spin" />
                            {{ scanProgress.status }}
                        </span>
                        <span class="font-mono text-muted-foreground">
                            {{ Math.round(scanProgress.progress * 100) }}%
                        </span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-primary/20">
                        <div
                            class="h-full bg-primary transition-all duration-300"
                            :style="{ width: `${Math.round(scanProgress.progress * 100)}%` }"
                        ></div>
                    </div>
                </div>

                <!-- Review & Edit Extracted Vouchers Table -->
                <div class="rounded-xl border bg-card overflow-hidden">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b bg-muted/30 px-4 py-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="text-sm font-semibold">Hasil Deteksi Voucher</h4>
                            <span class="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary">
                                {{ scannedRows.length }} Voucher
                            </span>
                            <span
                                v-if="scannedRows.length > 0 && validVouchersCount > 0"
                                class="rounded-full bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-600 dark:text-emerald-400"
                            >
                                {{ validVouchersCount }} Siap
                            </span>
                            <span
                                v-if="incompleteVouchersCount > 0"
                                class="rounded-full bg-amber-500/10 px-2 py-0.5 text-xs font-semibold text-amber-600 dark:text-amber-400"
                            >
                                {{ incompleteVouchersCount }} Perlu Cek
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                class="h-8 gap-1.5 text-xs"
                                @click="addManualRow"
                            >
                                <Plus class="size-3.5" />
                                Tambah Voucher Manual
                            </Button>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-xs">
                            <thead class="bg-muted/40 text-left text-muted-foreground border-b">
                                <tr>
                                    <th class="py-2.5 px-3 font-medium w-10">No</th>
                                    <th class="py-2.5 px-3 font-medium min-w-[180px]">No. Seri Voucher</th>
                                    <th class="py-2.5 px-3 font-medium min-w-[200px]">Kode Voucher (HRN)</th>
                                    <th class="py-2.5 px-3 font-medium w-12 text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr
                                    v-for="(row, idx) in scannedRows"
                                    :key="row.id"
                                    :class="[
                                        'transition-colors',
                                        row.check_result && !row.check_result.is_valid
                                            ? 'bg-rose-50/70 dark:bg-rose-950/20 hover:bg-rose-100/60 dark:hover:bg-rose-950/30'
                                            : 'hover:bg-muted/20',
                                    ]"
                                >
                                    <td class="py-2 px-3 font-mono text-muted-foreground">
                                        {{ idx + 1 }}
                                    </td>
                                    <td class="py-2 px-3">
                                        <div class="space-y-1">
                                            <Input
                                                :model-value="row.serial_number"
                                                placeholder="Contoh: 3003 3812 0354"
                                                maxlength="14"
                                                class="h-8 font-mono text-xs"
                                                @input="onSerialInput(row, $event)"
                                            />
                                            <div class="flex items-center gap-1.5 text-[10px]">
                                                <span
                                                    :class="cleanDigits(row.serial_number).length === 12
                                                        ? 'text-emerald-600 dark:text-emerald-400 font-medium'
                                                        : 'text-amber-600 dark:text-amber-400'"
                                                >
                                                    {{ cleanDigits(row.serial_number).length }}/12 digit
                                                </span>
                                                <span
                                                    v-if="row.check_result && !row.check_result.is_valid"
                                                    class="text-rose-600 dark:text-rose-400 font-medium"
                                                >
                                                    • {{ row.check_result.status_message }}
                                                </span>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="py-2 px-3">
                                        <div class="space-y-1">
                                            <Input
                                                :model-value="row.hrn"
                                                placeholder="Contoh: 71125 61343 18480 01"
                                                class="h-8 font-mono text-xs"
                                                @input="onHrnInput(row, $event)"
                                            />
                                            <div class="flex items-center gap-1.5 text-[10px]">
                                                <span
                                                    :class="cleanDigits(row.hrn).length >= 14 && cleanDigits(row.hrn).length <= 17
                                                        ? 'text-emerald-600 dark:text-emerald-400 font-medium'
                                                        : 'text-amber-600 dark:text-amber-400 font-medium'"
                                                >
                                                    {{ cleanDigits(row.hrn).length }} digit
                                                </span>
                                                <span v-if="cleanDigits(row.hrn).length === 17" class="text-muted-foreground text-[10px]">
                                                    (Telkomsel)
                                                </span>
                                                <span v-else-if="row.hrn.trim() && cleanDigits(row.hrn).length < 14" class="text-amber-600 dark:text-amber-400">
                                                    (kurang {{ 14 - cleanDigits(row.hrn).length }})
                                                </span>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="py-2 px-3 text-center">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon-sm"
                                            class="text-destructive hover:bg-destructive/10"
                                            @click="removeRow(idx)"
                                        >
                                            <Trash2 class="size-3.5" />
                                        </Button>
                                    </td>
                                </tr>
                                <tr v-if="scannedRows.length === 0">
                                    <td colspan="4" class="py-8 text-center text-muted-foreground">
                                        Belum ada voucher yang dipindai.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Bottom Action Controls -->
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t bg-muted/10 p-4">
                        <p class="text-xs text-muted-foreground">
                            Pastikan katalog paket sudah dipilih serta nomor seri dan HRN sesuai fisik voucher.
                        </p>

                        <div class="flex items-center gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="isSubmitting"
                                as-child
                            >
                                <a href="/admin/vouchers">Batal</a>
                            </Button>
                            <Button
                                type="button"
                                :disabled="!isPhotoSubmitValid || isSubmitting || isScanning"
                                class="gap-2"
                                @click="submitPhotoRows"
                            >
                                <Loader2 v-if="isSubmitting" class="size-4 animate-spin" />
                                <FileUp v-else class="size-4" />
                                Mulai Import ({{ scannedRows.length }} Voucher)
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- =================================================================== -->
        <!-- TAB 2: UNGGAH FILE CSV -->
        <!-- =================================================================== -->
        <div v-else class="grid max-w-3xl gap-4">
            <form
                class="space-y-6 rounded-xl border p-6"
                @submit.prevent="submitCsv"
            >
                <div class="grid gap-2">
                    <Label for="file">File CSV <span class="text-destructive">*</span></Label>
                    <Input
                        id="file"
                        type="file"
                        accept=".csv,.txt"
                        @change="onCsvChange"
                    />
                    <InputError :message="csvForm.errors.file" />
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="csvForm.processing || !selectedProductId">
                        <FileUp class="size-4" />
                        Mulai Import CSV
                    </Button>
                    <Button variant="outline" as-child>
                        <a href="/admin/vouchers">Batal</a>
                    </Button>
                </div>
            </form>

            <div class="rounded-xl border p-6">
                <h3 class="mb-2 flex items-center gap-2 font-medium">
                    <UploadCloud class="size-4" /> Format File CSV
                </h3>
                <p class="mb-3 text-sm text-muted-foreground">
                    File CSV boleh tanpa header atau dengan header. Kolom
                    dipisahkan koma, titik koma, atau tab dengan urutan:
                    <span class="font-mono">serial_number, hrn</span>.
                    Nama, deskripsi, dan harga voucher akan mengacu otomatis pada Katalog Paket yang dipilih di atas.
                </p>
                <pre class="overflow-x-auto rounded-md bg-muted p-3 text-xs">serial_number,hrn
300338120354,71125613431848001
300338120355,71125613431848002</pre>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="mt-3 gap-2"
                    @click="showDownloadTemplateDialog = true"
                >
                    <Download class="size-4" />
                    Unduh Template CSV
                </Button>
            </div>
        </div>
    </div>

    <!-- MODAL: UNDUH TEMPLATE CSV -->
    <Dialog v-model:open="showDownloadTemplateDialog">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <Download class="size-5 text-primary" />
                    Unduh Template CSV Voucher
                </DialogTitle>
                <DialogDescription>
                    File CSV yang diunduh dapat langsung diedit di Excel atau text editor dengan format:
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3 py-2 text-xs">
                <div class="rounded-md border bg-muted/30 p-3 font-mono text-[11px]">
                    <div>serial_number,hrn</div>
                    <div class="text-muted-foreground">300338120354,71125613431848001</div>
                </div>
                <ul class="list-disc pl-4 space-y-1 text-muted-foreground">
                    <li><strong>serial_number</strong>: Nomor seri voucher (12 digit angka).</li>
                    <li><strong>hrn</strong>: Kode voucher rahasia / garukan (14-17 digit angka).</li>
                </ul>
            </div>

            <DialogFooter class="gap-2 sm:gap-0">
                <Button variant="outline" @click="showDownloadTemplateDialog = false">
                    Tutup
                </Button>
                <Button class="gap-1.5" @click="triggerTemplateDownload">
                    <Download class="size-4" />
                    Unduh Sekarang (.csv)
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <!-- MODAL: PROGRESS & HASIL UPLOAD VOUCHER -->
    <Dialog :open="showSubmitModal">
        <DialogContent class="sm:max-w-md [&>button]:hidden">
            <!-- 1. State Processing -->
            <div v-if="submitStatus === 'processing'" class="py-6 text-center space-y-4">
                <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-primary/10 text-primary">
                    <Loader2 class="size-8 animate-spin" />
                </div>
                <div class="space-y-1.5">
                    <h3 class="text-base font-semibold">Memproses Import Voucher...</h3>
                    <p class="text-xs text-muted-foreground max-w-sm mx-auto">
                        Sistem sedang menyimpan data voucher ke inventori.
                    </p>
                    <div v-if="submitBatchProgress.total > 0" class="pt-2 text-xs font-medium text-foreground">
                        Menyimpan: {{ submitBatchProgress.processed }} dari {{ submitBatchProgress.total }} voucher
                        <div class="flex items-center justify-center gap-3 pt-1 text-[11px]">
                            <span class="text-emerald-600 dark:text-emerald-400 font-semibold">✓ {{ submitBatchProgress.stored }} Disimpan</span>
                            <span v-if="submitBatchProgress.skipped + submitBatchProgress.failed > 0" class="text-rose-600 dark:text-rose-400 font-semibold">✗ {{ submitBatchProgress.skipped + submitBatchProgress.failed }} Gagal</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. State Success -->
            <div v-else-if="submitStatus === 'success'" class="py-6 text-center space-y-4">
                <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                    <CheckCircle2 class="size-8" />
                </div>
                <div class="space-y-1.5">
                    <h3 class="text-base font-semibold text-foreground">Import Voucher Berhasil!</h3>
                    <p class="text-xs text-muted-foreground max-w-sm mx-auto">
                        {{ submitSuccessCount }} voucher telah berhasil disimpan ke inventori.
                    </p>
                </div>
                <div class="flex flex-col sm:flex-row items-center justify-center gap-2 pt-2">
                    <Button variant="outline" class="w-full sm:w-auto text-xs" @click="resetAndUploadMore">
                        Upload Lagi
                    </Button>
                    <Button class="w-full sm:w-auto text-xs gap-1.5" @click="goToVoucherIndex">
                        Ke Daftar Voucher
                    </Button>
                </div>
            </div>

            <!-- 3. State Error -->
            <div v-else class="py-6 text-center space-y-4">
                <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-destructive/10 text-destructive">
                    <AlertCircle class="size-8" />
                </div>
                <div class="space-y-2">
                    <h3 class="text-base font-semibold text-destructive">Voucher Bermasalah / Gagal Disimpan</h3>
                    <p class="text-xs text-muted-foreground">
                        Periksa rincian kegagalan berikut. Baris yang bermasalah tetap tersimpan di tabel untuk Anda perbaiki.
                    </p>
                    <div class="max-h-52 overflow-y-auto rounded-lg border border-destructive/20 bg-destructive/5 p-3 text-left text-xs leading-relaxed text-destructive/90 whitespace-pre-wrap font-mono">
                        {{ submitErrorMessage }}
                    </div>
                </div>
                <div class="pt-2">
                    <Button variant="outline" class="w-full text-xs" @click="showSubmitModal = false">
                        Tutup dan Perbaiki Data
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
