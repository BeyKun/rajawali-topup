<script setup lang="ts">
import { useForm, useHttp } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    Check,
    CheckCircle2,
    ChevronDown,
    ScanSearch,
    Search,
    X,
} from '@lucide/vue';
import { onClickOutside } from '@vueuse/core';
import { computed, nextTick, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SearchableCityMultiSelect, {
    type CityOption,
} from '@/components/SearchableCityMultiSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { formatRupiah } from '@/lib/format';
import {
    cleanDigits,
    formatHrn,
    formatSerialNumber,
    handleFormattedInput,
} from '@/lib/voucherFormat';
import type { ProductCatalogOption, VoucherCheckResult } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/admin/dashboard' },
            { title: 'Voucher', href: '/admin/vouchers' },
            { title: 'Input Voucher', href: '/admin/vouchers/create' },
        ],
    },
});

const props = defineProps<{
    is_super_admin?: boolean;
    cities?: CityOption[];
    products?: ProductCatalogOption[];
}>();

const form = useForm({
    product_id: null as number | null,
    serial_number: '',
    hrn: '',
    city_ids: [] as number[],
});

// Searchable Katalog Paket Dropdown
const isCatalogOpen = ref(false);
const catalogSelectRef = ref<HTMLElement | null>(null);
const catalogSearchInputRef = ref<HTMLInputElement | null>(null);
const catalogSearchQuery = ref('');

onClickOutside(catalogSelectRef, () => {
    isCatalogOpen.value = false;
});

function toggleCatalogSelect(): void {
    isCatalogOpen.value = !isCatalogOpen.value;
    if (isCatalogOpen.value) {
        catalogSearchQuery.value = '';
        nextTick(() => {
            catalogSearchInputRef.value?.focus();
        });
    }
}

const filteredProducts = computed(() => {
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
    if (form.product_id === null) return null;
    return (props.products || []).find((p) => p.id === form.product_id) ?? null;
});

function selectProduct(product: ProductCatalogOption): void {
    form.product_id = product.id;
    form.clearErrors('product_id');
    isCatalogOpen.value = false;
}

const checkRequest = useHttp<{ serial_number: string }, VoucherCheckResult>({
    serial_number: '',
});

const preview = ref<VoucherCheckResult | null>(null);
const checkError = ref<string | null>(null);

function onSerialInput(event: Event): void {
    handleFormattedInput(event, formatSerialNumber, (val) => {
        let clean = cleanDigits(val);
        if (clean.length > 12) {
            clean = clean.slice(0, 12);
        }
        form.serial_number = formatSerialNumber(clean);
    });
}

function onHrnInput(event: Event): void {
    handleFormattedInput(event, formatHrn, (val) => {
        form.hrn = val;
    });
}

async function checkSerial(): Promise<void> {
    const cleanSerial = cleanDigits(form.serial_number);
    if (!cleanSerial) {
        checkError.value = 'Isi serial number terlebih dahulu.';
        return;
    }

    checkRequest.serial_number = cleanSerial;
    checkError.value = null;
    preview.value = null;

    try {
        const result = await checkRequest.post('/admin/vouchers/check');
        preview.value = result;

        if (!result.is_valid) {
            checkError.value = result.status_message;
        }
    } catch {
        checkError.value = 'Gagal menghubungi server. Silakan coba lagi.';
    }
}

function submit(): void {
    if (!form.product_id) {
        form.setError('product_id', 'Katalog paket wajib dipilih.');
        return;
    }

    if (props.is_super_admin && form.city_ids.length === 0) {
        form.setError('city_ids', 'Wilayah berlaku wajib dipilih minimal satu kabupaten/kota.');
        return;
    }

    form.transform((data) => ({
        ...data,
        serial_number: cleanDigits(data.serial_number),
        hrn: cleanDigits(data.hrn),
    })).post('/admin/vouchers');
}
</script>

<template>
    <div class="flex h-full flex-1 flex-col gap-4 p-4">
        <div class="flex items-center gap-3">
            <Button variant="ghost" size="icon-sm" as-child>
                <a href="/admin/vouchers" aria-label="Kembali">
                    <ArrowLeft class="size-4" />
                </a>
            </Button>
            <Heading
                title="Input Voucher Fisik"
                description="Pilih katalog paket yang tersedia, lalu masukkan serial number dan HRN."
            />
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <form
                class="space-y-6 rounded-xl border p-6"
                @submit.prevent="submit"
            >
                <!-- Katalog Paket Dropdown (Wajib) -->
                <div class="grid gap-2">
                    <Label for="catalog_select">
                        Katalog Paket <span class="text-destructive">*</span>
                    </Label>
                    <div ref="catalogSelectRef" class="relative">
                        <button
                            id="catalog_select"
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
                                :class="{ 'rotate-180': isCatalogOpen }"
                            />
                        </button>

                        <div
                            v-if="isCatalogOpen"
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
                                    v-if="filteredProducts.length === 0"
                                    class="py-4 text-center text-xs text-muted-foreground"
                                >
                                    {{
                                        (props.products || []).length === 0
                                            ? 'Belum ada katalog paket aktif. Hubungi Super Admin untuk menambahkan katalog.'
                                            : `Tidak ada paket yang cocok dengan "${catalogSearchQuery}"`
                                    }}
                                </div>
                                <button
                                    v-for="product in filteredProducts"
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
                                        v-if="form.product_id === product.id"
                                        class="size-4 shrink-0 text-primary"
                                    />
                                </button>
                            </div>
                        </div>
                    </div>
                    <InputError :message="form.errors.product_id" />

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
                </div>

                <div class="grid gap-2">
                    <Label for="serial_number">
                        Serial Number (12 digit) <span class="text-destructive">*</span>
                    </Label>
                    <div class="flex gap-2">
                        <Input
                            id="serial_number"
                            :model-value="form.serial_number"
                            inputmode="numeric"
                            maxlength="14"
                            placeholder="3003 3812 0354"
                            @input="onSerialInput"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="checkRequest.processing"
                            @click="checkSerial"
                        >
                            <Spinner v-if="checkRequest.processing" />
                            <ScanSearch v-else class="size-4" />
                            Cek
                        </Button>
                    </div>
                    <InputError :message="form.errors.serial_number" />
                </div>

                <div class="grid gap-2">
                    <Label for="hrn">
                        HRN (17 digit) <span class="text-destructive">*</span>
                    </Label>
                    <Input
                        id="hrn"
                        :model-value="form.hrn"
                        inputmode="numeric"
                        maxlength="20"
                        placeholder="71125 61343 18480 01"
                        @input="onHrnInput"
                    />
                    <InputError :message="form.errors.hrn" />
                    <p class="text-xs text-muted-foreground">
                        Kode rahasia disimpan terenkripsi dan tidak pernah
                        ditampilkan kembali.
                    </p>
                </div>

                <div v-if="props.is_super_admin" class="grid gap-2">
                    <Label>Wilayah Berlaku <span class="text-destructive">*</span></Label>
                    <SearchableCityMultiSelect
                        v-model="form.city_ids"
                        :cities="props.cities || []"
                        placeholder="Pilih satu atau beberapa wilayah..."
                    />
                    <InputError :message="form.errors.city_ids" />
                    <p class="text-xs text-muted-foreground">
                        Wajib memilih minimal satu kabupaten/kota yang dapat menjual voucher ini.
                    </p>
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        Simpan Voucher
                    </Button>
                    <Button variant="outline" as-child>
                        <a href="/admin/vouchers">Batal</a>
                    </Button>
                </div>
            </form>

            <div class="rounded-xl border p-6">
                <h3 class="mb-4 font-medium">Preview Validasi Telkomsel</h3>

                <div
                    v-if="checkError"
                    class="flex items-start gap-2 rounded-md border border-destructive/40 bg-destructive/5 p-4 text-sm text-destructive"
                >
                    <AlertTriangle class="mt-0.5 size-4 shrink-0" />
                    <span>{{ checkError }}</span>
                </div>

                <div v-else-if="preview" class="space-y-3 text-sm">
                    <p
                        class="flex items-center gap-2 font-medium text-emerald-600"
                    >
                        <CheckCircle2 class="size-4" />
                        Voucher valid &amp; tersedia
                    </p>
                    <dl class="grid grid-cols-3 gap-y-2">
                        <dt class="text-muted-foreground">Nama Paket</dt>
                        <dd class="col-span-2">{{ preview.name || '-' }}</dd>
                        <dt class="text-muted-foreground">Kuota</dt>
                        <dd class="col-span-2">
                            {{ preview.description || '-' }}
                        </dd>
                        <dt class="text-muted-foreground">Masa Aktif</dt>
                        <dd class="col-span-2">
                            {{ preview.validity || '-' }} hari
                        </dd>
                        <dt class="text-muted-foreground">Kadaluarsa</dt>
                        <dd class="col-span-2">
                            {{ preview.expired_date || '-' }}
                        </dd>
                        <dt class="text-muted-foreground">Region</dt>
                        <dd class="col-span-2">{{ preview.region || '-' }}</dd>
                        <dt class="text-muted-foreground">Status</dt>
                        <dd class="col-span-2">
                            {{ preview.status_message }} (kode
                            {{ preview.status_code }})
                        </dd>
                    </dl>
                </div>

                <div
                    v-else
                    class="flex h-40 items-center justify-center text-center text-sm text-muted-foreground"
                >
                    Klik "Cek" untuk memvalidasi serial number ke API
                    Telkomsel sebelum menyimpan.
                </div>
            </div>
        </div>
    </div>
</template>
