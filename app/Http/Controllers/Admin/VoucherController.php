<?php

namespace App\Http\Controllers\Admin;

use App\Enums\VoucherStatus;
use App\Events\CatalogUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\VoucherCheckRequest;
use App\Http\Requests\Admin\VoucherRequest;
use App\Http\Requests\Admin\VoucherUpdateRequest;
use App\Jobs\ValidateVoucherBatchJob;
use App\Models\City;
use App\Models\Product;
use App\Models\Voucher;
use App\Services\TelkomselVoucherService;
use App\Services\VoucherInventoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class VoucherController extends Controller
{
    public function __construct(
        private readonly TelkomselVoucherService $telkomsel,
        private readonly VoucherInventoryService $inventory,
    ) {}

    /**
     * Display a filtered, paginated list of vouchers plus per-status counts.
     */
    public function index(Request $request): Response
    {
        $filters = [
            'status' => $request->string('status')->toString() ?: null,
            'search' => $request->string('search')->toString() ?: null,
        ];

        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();
        $cityIds = $request->user()?->isKabupatenAdmin() ? $request->user()->managedCityIds() : null;
        $cities = $isSuperAdmin
            ? City::query()
                ->with('province:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (City $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'province_name' => $c->province?->name,
                ])
                ->all()
            : [];

        $vouchers = Voucher::query()
            ->with(['product:id,name,quota_description,sell_price,hpp_price', 'cities:id'])
            ->forCity($cityIds)
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['search'], function (Builder $query, string $search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('serial_number', 'like', "%{$search}%")
                        ->orWhere('redeemed_msisdn', 'like', "%{$search}%")
                        ->orWhereHas('product', function (Builder $p) use ($search): void {
                            $p->where('name', 'like', "%{$search}%")
                                ->orWhere('quota_description', 'like', "%{$search}%");
                        });
                });
            })
            ->latest('created_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'product_id' => $voucher->product_id,
                'serial_number' => $voucher->serial_number,
                'product_name' => $voucher->product?->name,
                'title' => $voucher->product?->name,
                'description' => $voucher->product?->quota_description,
                'sell_price' => $voucher->product !== null ? (float) $voucher->product->sell_price : null,
                'hpp_price' => $voucher->product !== null ? (float) $voucher->product->hpp_price : null,
                'margin_percentage' => ($voucher->product !== null && (float) $voucher->product->hpp_price > 0)
                    ? (float) round((((float) $voucher->product->sell_price - (float) $voucher->product->hpp_price) / (float) $voucher->product->hpp_price) * 100, 2)
                    : 0.0,
                'city_ids' => $voucher->cities->pluck('id')->all() ?: ($voucher->city_id ? [$voucher->city_id] : []),
                'status' => $voucher->status->value,
                'region' => $voucher->region,
                'expired_date' => $voucher->expired_date,
                'redeemed_msisdn' => $voucher->redeemed_msisdn,
                'deactivation_reason' => $voucher->deactivation_reason,
                'deactivated_at' => $voucher->deactivated_at?->toIso8601String(),
                'created_at' => $voucher->created_at?->toIso8601String(),
            ]);

        $products = $this->availableCatalogOptions($cityIds, includeInactive: true);

        return Inertia::render('admin/vouchers/Index', [
            'vouchers' => $vouchers,
            'filters' => $filters,
            'statusCounts' => $this->statusCounts($cityIds),
            'is_super_admin' => $isSuperAdmin,
            'cities' => $cities,
            'products' => $products,
        ]);
    }

    /**
     * Show the single voucher input form.
     */
    public function create(Request $request): Response
    {
        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();
        $cityIds = $request->user()?->isKabupatenAdmin() ? $request->user()->managedCityIds() : null;
        $cities = $isSuperAdmin
            ? City::query()
                ->with('province:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (City $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'province_name' => $c->province?->name,
                ])
                ->all()
            : [];

        return Inertia::render('admin/vouchers/Create', [
            'is_super_admin' => $isSuperAdmin,
            'cities' => $cities,
            'products' => $this->availableCatalogOptions($cityIds),
        ]);
    }

    /**
     * Validate a serial number against Telkomsel and return the preview.
     *
     * This endpoint never persists anything; it is only used by the AJAX
     * "Cek Validitas" button before the operator submits the form.
     */
    public function check(VoucherCheckRequest $request): JsonResponse
    {
        $serialNumber = $request->string('serial_number')->toString();

        if (Voucher::query()->where('serial_number', $serialNumber)->exists()) {
            $existing = Voucher::query()->with('product')->where('serial_number', $serialNumber)->first();

            return response()->json([
                'name' => $existing?->product?->name,
                'description' => $existing?->product?->quota_description,
                'validity' => null,
                'expired_date' => null,
                'region' => null,
                'status_code' => 0,
                'is_valid' => false,
                'status_message' => "Voucher dengan serial number {$serialNumber} sudah pernah ada di inventori.",
            ]);
        }

        $result = $this->telkomsel->checkVoucher($serialNumber);

        return response()->json([
            'name' => $result['name'],
            'description' => $result['description'],
            'validity' => $result['validity'],
            'expired_date' => $result['expired_date'],
            'region' => $result['region'],
            'status_code' => $result['status_code'],
            'is_valid' => $result['is_valid'],
            'status_message' => $result['status_message'],
        ]);
    }

    /**
     * Validate and store a single voucher into the inventory.
     */
    public function store(VoucherRequest $request): RedirectResponse
    {
        $cityIds = $request->user()?->isSuperAdmin()
            ? (array) $request->input('city_ids', [])
            : ($request->user() ? $request->user()->managedCityIds() : []);

        try {
            $voucher = $this->inventory->addVoucher(
                serialNumber: $request->string('serial_number')->toString(),
                hrn: $request->string('hrn')->toString(),
                adminId: $request->user()?->id,
                cityIds: $cityIds,
                validateTelkomsel: true,
                productId: $request->integer('product_id'),
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Voucher {$voucher->serial_number} berhasil ditambahkan ke inventori.",
        ]);

        return to_route('admin.vouchers.index');
    }

    /**
     * Update an existing voucher.
     */
    public function update(VoucherUpdateRequest $request, Voucher $voucher): RedirectResponse
    {
        if ($voucher->status === VoucherStatus::Redeemed) {
            throw ValidationException::withMessages([
                'voucher' => 'Voucher yang sudah diredeem tidak dapat diedit.',
            ]);
        }

        if ($request->user()?->isKabupatenAdmin()) {
            $userCityIds = $request->user()->managedCityIds();
            $hasAccess = in_array($voucher->city_id, $userCityIds, true)
                || $voucher->cities()->whereIn('cities.id', $userCityIds)->exists();
            abort_unless($hasAccess, 403, 'Anda tidak berhak mengubah voucher di luar wilayah Anda.');
        }

        $voucher->product_id = $request->integer('product_id');
        $voucher->serial_number = $request->string('serial_number')->toString();
        if ($request->filled('hrn')) {
            $voucher->hrn = $request->string('hrn')->toString();
        }

        $newStatus = VoucherStatus::from($request->string('status')->toString());
        $voucher->status = $newStatus;

        if ($newStatus === VoucherStatus::Available) {
            $voucher->deactivation_reason = null;
            $voucher->deactivated_at = null;
        }

        if ($request->user()?->isSuperAdmin() && $request->has('city_ids')) {
            $cityIds = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('city_ids', [])))));
            $voucher->cities()->sync($cityIds);
            $voucher->city_id = count($cityIds) === 1 ? $cityIds[0] : null;
        }

        $voucher->save();
        CatalogUpdated::dispatchSafely('voucher_updated');

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Voucher {$voucher->serial_number} berhasil diperbarui.",
        ]);

        return to_route('admin.vouchers.index');
    }

    /**
     * Delete a voucher, but only while it is still available.
     */
    public function destroy(Voucher $voucher): RedirectResponse
    {
        try {
            $this->inventory->deleteAvailableVoucher($voucher);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Voucher berhasil dihapus.']);

        return to_route('admin.vouchers.index');
    }

    /**
     * Show the bulk import form.
     */
    public function bulk(Request $request): Response
    {
        $isSuperAdmin = (bool) $request->user()?->isSuperAdmin();
        $cities = $isSuperAdmin
            ? City::query()
                ->with('province:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (City $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'province_name' => $c->province?->name,
                ])
                ->all()
            : [];

        $userId = $request->user()?->id;

        $cityIds = $request->user()?->isKabupatenAdmin() ? $request->user()->managedCityIds() : null;

        $products = $this->availableCatalogOptions($cityIds);

        return Inertia::render('admin/vouchers/Bulk', [
            'is_super_admin' => $isSuperAdmin,
            'cities' => $cities,
            'latest_batch' => $userId ? Cache::get("voucher_batch_latest_{$userId}") : null,
            'products' => $products,
        ]);
    }

    /**
     * Parse an uploaded CSV and dispatch a background validation job.
     */
    public function bulkStore(Request $request): RedirectResponse|JsonResponse
    {
        $rules = [
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'file' => ['nullable', 'required_without:rows', 'file', 'mimes:csv,txt', 'max:5120'],
            'rows' => ['nullable', 'required_without:file', 'array', 'min:1'],
            'rows.*.serial_number' => ['required_with:rows', 'string'],
            'rows.*.hrn' => ['required_with:rows', 'string'],
        ];

        if ($request->user()?->isSuperAdmin()) {
            $rules['city_ids'] = ['required', 'array', 'min:1'];
            $rules['city_ids.*'] = ['integer', 'exists:cities,id'];
        }

        $messages = [
            'product_id.required' => 'Katalog paket wajib dipilih.',
            'product_id.integer' => 'Katalog paket tidak valid.',
            'product_id.exists' => 'Katalog paket yang dipilih tidak tersedia atau tidak aktif.',
            'city_ids.required' => 'Wilayah berlaku wajib dipilih minimal satu kabupaten/kota.',
            'city_ids.min' => 'Wilayah berlaku wajib dipilih minimal satu kabupaten/kota.',
        ];

        $validated = $request->validate($rules, $messages);

        $productId = (int) $validated['product_id'];
        $cityIds = $request->user()?->isSuperAdmin()
            ? (array) ($validated['city_ids'] ?? [])
            : ($request->user() ? $request->user()->managedCityIds() : []);

        if ($request->hasFile('file')) {
            try {
                $rows = $this->parseCsv($request->file('file')->getRealPath());
            } catch (Throwable $exception) {
                throw ValidationException::withMessages([
                    'file' => 'Gagal membaca file: '.$exception->getMessage(),
                ]);
            }

            if ($rows === []) {
                throw ValidationException::withMessages([
                    'file' => 'File tidak memuat baris data yang valid.',
                ]);
            }

            Storage::disk('local')->put(
                'voucher-imports/'.now()->format('YmdHis').'-'.uniqid().'.csv',
                $request->file('file')->getContent() ?? '',
            );
        } else {
            /** @var array<int, array{serial_number: string, hrn: string}> $rawRows */
            $rawRows = (array) $validated['rows'];
            $rows = [];

            foreach ($rawRows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $rawSerial = is_string($row['serial_number'] ?? null)
                    ? $row['serial_number']
                    : (is_array($row['serial_number'] ?? null) ? implode('', array_filter($row['serial_number'], 'is_string')) : '');

                $serial = (string) preg_replace('/\D/', '', trim($rawSerial));
                if (strlen($serial) > 12) {
                    $serial = substr($serial, 0, 12);
                }

                $rawHrn = is_string($row['hrn'] ?? null)
                    ? $row['hrn']
                    : (is_array($row['hrn'] ?? null) ? implode('', array_filter($row['hrn'], 'is_string')) : '');

                $hrn = (string) preg_replace('/\s+/', '', trim($rawHrn));

                if ($serial !== '' && $hrn !== '') {
                    $rows[] = [
                        'serial_number' => $serial,
                        'hrn' => $hrn,
                    ];
                }
            }

            if ($rows === []) {
                throw ValidationException::withMessages([
                    'rows' => 'Daftar voucher hasil scan kosong atau tidak valid.',
                ]);
            }
        }

        $errorKey = $request->hasFile('file') ? 'file' : 'rows';
        $serials = array_column($rows, 'serial_number');

        // Cek duplikasi di dalam input / file yang diunggah itu sendiri
        $counts = array_count_values($serials);
        $duplicatesInInput = array_keys(array_filter($counts, fn (int $count): bool => $count > 1));

        if (! empty($duplicatesInInput)) {
            $formattedDuplicates = implode(', ', array_slice($duplicatesInInput, 0, 5));
            if (count($duplicatesInInput) > 5) {
                $formattedDuplicates .= ' (+ '.(count($duplicatesInInput) - 5).' lainnya)';
            }

            throw ValidationException::withMessages([
                $errorKey => "Terdapat nomor seri yang terduplikasi di dalam data import: {$formattedDuplicates}.",
            ]);
        }

        // Cek apakah ada nomor seri yang sudah pernah ada di database
        $existingSerials = Voucher::query()
            ->whereIn('serial_number', $serials)
            ->pluck('serial_number')
            ->all();

        if (! empty($existingSerials)) {
            $formattedExisting = implode(', ', array_slice($existingSerials, 0, 5));
            if (count($existingSerials) > 5) {
                $formattedExisting .= ' (+ '.(count($existingSerials) - 5).' lainnya)';
            }

            throw ValidationException::withMessages([
                $errorKey => "Voucher dengan nomor seri berikut sudah pernah ada di inventori: {$formattedExisting}.",
            ]);
        }

        $batchId = (string) Str::uuid();

        Cache::put("voucher_batch_{$batchId}", [
            'id' => $batchId,
            'status' => 'processing',
            'total' => count($rows),
            'processed' => 0,
            'stored' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ], now()->addHours(24));

        ValidateVoucherBatchJob::dispatch(
            $rows,
            $request->user()?->id,
            $cityIds,
            null,
            $batchId,
            productId: $productId,
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'batch_id' => $batchId,
                'count' => count($rows),
                'message' => sprintf('Import %d voucher sedang diproses.', count($rows)),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'info',
            'message' => sprintf('Import %d baris diproses di antrean. Validasi Telkomsel sedang berjalan...', count($rows)),
        ]);

        return to_route('admin.vouchers.bulk')
            ->with('bulk_batch_id', $batchId)
            ->with('bulk_result', [
                'success' => true,
                'batch_id' => $batchId,
                'count' => count($rows),
                'message' => sprintf('Import %d voucher sedang divalidasi ke sistem Telkomsel.', count($rows)),
            ]);
    }

    /**
     * Check status and error report of a bulk voucher import batch.
     */
    public function batchStatus(string $batchId): JsonResponse
    {
        $batch = Cache::get("voucher_batch_{$batchId}");

        if (! $batch) {
            return response()->json([
                'status' => 'not_found',
                'message' => 'Batch tidak ditemukan atau sudah kedaluwarsa.',
            ], 404);
        }

        return response()->json($batch);
    }

    /**
     * Get the latest batch result for current logged in admin.
     */
    public function latestBatchStatus(Request $request): JsonResponse
    {
        $userId = $request->user()?->id;
        $batch = $userId ? Cache::get("voucher_batch_latest_{$userId}") : null;

        if (! $batch) {
            return response()->json(['status' => 'none']);
        }

        return response()->json($batch);
    }

    /**
     * Per-status voucher counters for the index summary.
     *
     * @return array<string, int>
     */
    private function statusCounts(int|array|null $cityId = null): array
    {
        $raw = Voucher::query()
            ->forCity($cityId)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];

        foreach (VoucherStatus::cases() as $status) {
            $counts[$status->value] = (int) $raw->get($status->value, 0);
        }

        return $counts;
    }

    /**
     * Catalog options available for voucher creation, bulk import, and editing.
     *
     * Master catalogs created by Super Admin (`city_id = null`) are visible to
     * both Super Admin and Kabupaten Admin so they can assign vouchers to them.
     *
     * @param  array<int, int>|null  $cityIds
     * @return array<int, array{id: int, name: string, quota_description: string, validity_days: int, sell_price: float, hpp_price: float}>
     */
    private function availableCatalogOptions(?array $cityIds = null, bool $includeInactive = false): array
    {
        return Product::query()
            ->when(! $includeInactive, fn (Builder $q) => $q->where('is_active', true))
            ->when($cityIds !== null, function (Builder $q) use ($cityIds): void {
                $q->where(function (Builder $inner) use ($cityIds): void {
                    $inner->whereNull('products.city_id');
                    if (! empty($cityIds)) {
                        $inner->orWhereIn('products.city_id', $cityIds)
                            ->orWhereHas('vouchers', fn (Builder $vq) => $vq->forCity($cityIds));
                    }
                });
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'quota_description', 'validity_days', 'sell_price', 'hpp_price'])
            ->map(fn (Product $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'quota_description' => $p->quota_description,
                'validity_days' => (int) $p->validity_days,
                'sell_price' => (float) $p->sell_price,
                'hpp_price' => (float) $p->hpp_price,
            ])
            ->values()
            ->all();
    }

    /**
     * Parse a CSV file into normalized voucher rows (serial_number, hrn).
     *
     * The parser tolerates comma, semicolon or tab delimiters and skips an
     * optional header row whose first cell is not a serial number.
     *
     * @return array<int, array{serial_number: string, hrn: string}>
     */
    private function parseCsv(string|false $path): array
    {
        if ($path === false || ! is_readable($path)) {
            throw new \RuntimeException('Berkas tidak dapat dibaca.');
        }

        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new \RuntimeException('Berkas tidak dapat dibuka.');
        }

        $rows = [];
        $isHeader = true;
        $delimiter = $this->detectDelimiter($path);

        while (($line = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }

            [$serial, $hrn] = array_pad($line, 2, null);

            $serial = preg_replace('/\D/', '', trim((string) $serial));
            if (strlen($serial) > 12) {
                $serial = substr($serial, 0, 12);
            }
            $hrn = preg_replace('/\s+/', '', trim((string) $hrn));

            if ($isHeader) {
                $isHeader = false;

                if (! ctype_digit($serial)) {
                    continue;
                }
            }

            if ($serial === '' || $hrn === '') {
                continue;
            }

            $rows[] = [
                'serial_number' => $serial,
                'hrn' => $hrn,
            ];
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Best-effort delimiter detection for a CSV file (tab, semicolon, comma).
     */
    private function detectDelimiter(string $path): string
    {
        $sample = (string) file_get_contents($path, false, null, 0, 4096);

        $candidates = ["\t" => substr_count($sample, "\t"), ';' => substr_count($sample, ';'), ',' => substr_count($sample, ',')];

        arsort($candidates);

        $delimiter = (string) array_key_first($candidates);

        return $delimiter === '' ? ',' : $delimiter;
    }
}
