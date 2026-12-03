<?php

namespace App\Filament\Pages;

use App\Enums\GatewayChannel;
use App\Enums\GatewayStatus;
use App\Enums\PaymentMethod;
use App\Enums\WorkOrderStatus;
use App\Filament\Support\ServiceAction;
use App\Models\GatewayCharge;
use App\Models\Payment;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\GatewayPaymentService;
use App\Services\PaymentService;
use App\Support\Format;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Pages\Page;
use Filament\Support\Enums\ActionSize;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * Kasir: pilih Work Order berstatus Selesai → isi biaya jasa & metode → bayar → nota.
 * Total dihitung ulang di server (PaymentService), browser hanya mengirim biaya jasa & metode.
 * Non-tunai lewat Midtrans: sistem membuat tagihan QRIS/VA, lalu status Lunas hanya
 * dari Midtrans (tombol "Cek status pembayaran"), bukan diisi kasir.
 * Tampilan: tiap Work Order sebagai kartu (gaya di theme.css, .bk-bayar).
 */
class Pembayaran extends Page implements HasTable
{
    use InteractsWithTable;

    /** Pilihan cepat biaya jasa di modal bayar. */
    public const FEE_PRESETS = [50_000, 75_000, 100_000, 150_000];

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Kasir';

    protected static ?string $navigationLabel = 'Pembayaran';

    protected static ?string $title = 'Pembayaran';

    protected static ?string $slug = 'pembayaran';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.pembayaran';

    public static function canAccess(): bool
    {
        return Gate::allows('proses-pembayaran');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = WorkOrder::query()->where('status', WorkOrderStatus::Selesai->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public function getSubheading(): ?string
    {
        return 'Servis yang sudah selesai dan menunggu dibayar.';
    }

    /** Ringkasan di atas daftar: jumlah menunggu & uang masuk hari ini. */
    protected function getViewData(): array
    {
        $today = Payment::query()->whereDate('paid_at', today());

        return [
            'waiting' => WorkOrder::query()->where('status', WorkOrderStatus::Selesai->value)->count(),
            'todayTotal' => (int) (clone $today)->sum('grand_total'),
            'todayCount' => (clone $today)->count(),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                WorkOrder::query()
                    ->where('status', WorkOrderStatus::Selesai->value)
                    ->with(['vehicle', 'customer', 'mechanic', 'items.sparepart', 'pendingCharge'])
                    ->withSum('items as parts_total', 'subtotal')
            )
            ->defaultSort('finished_at', 'asc')
            ->searchPlaceholder('Cari plat, WO, pelanggan')
            ->columns([
                Split::make([
                    // Kiri: nomor WO, plat besar, kendaraan & pelanggan
                    Stack::make([
                        TextColumn::make('number')
                            ->formatStateUsing(fn (string $state, WorkOrder $record): string => $state.' · selesai '.Format::tanggalJam($record->finished_at))
                            ->size(TextColumn\TextColumnSize::ExtraSmall)
                            ->weight(FontWeight::SemiBold)
                            ->color('gray'),
                        TextColumn::make('vehicle.plate_number')
                            ->extraAttributes(['class' => 'bk-plate'])
                            ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                                ->where('number', 'like', "%{$search}%")
                                ->orWhereHas('vehicle', fn (Builder $v) => $v->where('plate_number', 'like', "%{$search}%"))
                                ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', "%{$search}%")))),
                        TextColumn::make('customer.name')
                            ->formatStateUsing(fn (?string $state, WorkOrder $record): string => trim(($record->vehicle?->brand ?? '').' '.($record->vehicle?->model ?? '')).' · '.$state)
                            ->color('gray'),
                        // Tanda kalau sudah ada tagihan QRIS/VA yang menunggu dibayar
                        TextColumn::make('pendingCharge.channel')
                            ->formatStateUsing(fn ($state, WorkOrder $record): string => 'Menunggu '.$record->pendingCharge?->channel->getLabel().' · '.Format::rupiah($record->pendingCharge?->gross_amount))
                            ->badge()
                            ->color('warning'),
                    ])->space(1),

                    // Tengah: pekerjaan + sparepart + mekanik
                    Stack::make([
                        TextColumn::make('work_notes')
                            ->weight(FontWeight::SemiBold)
                            ->limit(90)
                            ->placeholder('Catatan pekerjaan kosong'),
                        TextColumn::make('mechanic.name')
                            ->formatStateUsing(fn (?string $state, WorkOrder $record): string => $this->itemsText($record).' · dikerjakan '.$state)
                            ->color('gray')
                            ->wrap(),
                    ])->space(1),

                    // Kanan: subtotal sparepart
                    TextColumn::make('parts_total')
                        ->default(0)
                        ->formatStateUsing(fn ($state): string => Format::rupiah($state))
                        ->description('Sparepart', position: 'above')
                        ->weight(FontWeight::Bold)
                        ->alignEnd()
                        ->grow(false)
                        ->extraAttributes(['class' => 'tabular-nums']),
                ])->from('md'),
            ])
            ->actions([
                $this->makeBayarTableAction(),
                $this->makeTagihanTableAction(),
            ])
            ->bulkActions([])
            // Antrean bayar biasanya pendek: tampil semua, tanpa pengaturan per halaman
            ->paginated(false)
            ->emptyStateIcon('heroicon-o-check-badge')
            ->emptyStateHeading('Semua sudah dibayar')
            ->emptyStateDescription('Work Order yang selesai diservis akan muncul di sini.');
    }

    protected function itemsText(WorkOrder $record): string
    {
        if ($record->items->isEmpty()) {
            return 'Tanpa sparepart';
        }

        return $record->items
            ->map(fn (WorkOrderItem $item): string => ($item->sparepart?->name ?? 'Sparepart').' ×'.$item->qty)
            ->join(', ');
    }

    protected function makeBayarTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('bayar')
            ->label('Proses bayar')
            ->button()
            ->size(ActionSize::Large)
            ->color('primary')
            ->modalHeading(fn (WorkOrder $record): string => $record->vehicle?->plate_number ?? $record->number)
            ->modalDescription(fn (WorkOrder $record): string => $record->number.' · '.trim(($record->vehicle?->brand ?? '').' '.($record->vehicle?->model ?? '')).' · '.$record->customer?->name)
            ->visible(fn (WorkOrder $record): bool => $record->pendingCharge === null)
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Bayar')
            ->form(fn (WorkOrder $record): array => [
                Forms\Components\Placeholder::make('rincian')
                    ->hiddenLabel()
                    ->content(fn () => view('filament.pages.partials.rincian-bayar', [
                        'workOrder' => $record->loadMissing(['items.sparepart', 'mechanic']),
                    ])),

                Forms\Components\TextInput::make('service_fee')
                    ->label('Biaya jasa')
                    ->prefix('Rp')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(PaymentService::MAX_SERVICE_FEE)
                    ->required()
                    ->live(debounce: 500)
                    // Tandai pilihan cepat yang cocok (atau kosongkan kalau diketik manual)
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $fee = (int) $state;
                        $set('fee_preset', in_array($fee, self::FEE_PRESETS, true) ? (string) $fee : null);
                    })
                    ->validationMessages([
                        'required' => 'Biaya jasa wajib diisi (isi 0 kalau tidak ada).',
                        'min' => 'Biaya jasa tidak boleh negatif.',
                    ]),

                // Pilihan cepat: hanya mengisi kolom biaya jasa, tidak ikut dikirim
                Forms\Components\ToggleButtons::make('fee_preset')
                    ->hiddenLabel()
                    ->options(collect(self::FEE_PRESETS)
                        ->mapWithKeys(fn (int $fee): array => [(string) $fee => Format::rupiah($fee)])
                        ->all())
                    ->inline()
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(function ($state, Set $set): void {
                        if (filled($state)) {
                            $set('service_fee', (int) $state);
                        }
                    }),

                Forms\Components\ToggleButtons::make('method')
                    ->label('Metode')
                    // Opsi berupa array (bukan class enum) supaya pilihan aktif memakai warna
                    // perunggu tema, tidak ikut warna badge enum (hijau/biru).
                    ->options([
                        PaymentMethod::Tunai->value => 'Tunai',
                        PaymentMethod::NonTunai->value => 'Non-tunai (QRIS / VA)',
                    ])
                    ->default(PaymentMethod::Tunai->value)
                    ->grouped()
                    ->live()
                    ->required(),

                // Non-tunai: pilih saluran Midtrans
                Forms\Components\ToggleButtons::make('channel')
                    ->label('Bayar lewat')
                    ->options(collect(GatewayChannel::cases())
                        ->mapWithKeys(fn (GatewayChannel $c): array => [$c->value => $c->getLabel()])
                        ->all())
                    ->default(GatewayChannel::Qris->value)
                    ->inline()
                    ->visible(fn (Get $get): bool => $get('method') === PaymentMethod::NonTunai->value)
                    ->required(fn (Get $get): bool => $get('method') === PaymentMethod::NonTunai->value)
                    ->helperText('Sistem membuat kode QRIS / nomor VA. Status lunas dikonfirmasi langsung oleh Midtrans.'),

                Forms\Components\Placeholder::make('total')
                    ->label('Total bayar')
                    ->content(function (Get $get) use ($record): HtmlString {
                        $total = $record->sparepartTotal() + max(0, (int) $get('service_fee'));

                        return new HtmlString(
                            '<span class="bk-total">'.e(Format::rupiah($total)).'</span>'
                            .'<span class="mt-1 block text-xs text-gray-500">Total dihitung ulang oleh sistem saat disimpan.</span>'
                        );
                    }),
            ])
            ->action(function (WorkOrder $record, array $data, Tables\Actions\Action $action): void {
                if (($data['method'] ?? null) === PaymentMethod::NonTunai->value) {
                    $charge = ServiceAction::run(
                        fn () => app(GatewayPaymentService::class)->createCharge($record, (int) $data['service_fee'], (string) ($data['channel'] ?? ''), auth()->user()),
                        null,
                        null,
                        $action,
                    );

                    if ($charge instanceof GatewayCharge) {
                        // Langsung buka tagihan (kode QR / nomor VA) untuk ditunjukkan ke pelanggan
                        $this->replaceMountedTableAction('tagihan', (string) $record->getKey());
                    }

                    return;
                }

                /** @var Payment|null $payment */
                $payment = ServiceAction::run(
                    fn () => app(PaymentService::class)->pay($record, (int) $data['service_fee'], $data['method'], auth()->user()),
                    'Pembayaran berhasil',
                    'Nota siap dicetak.',
                    $action,
                );

                if ($payment instanceof Payment) {
                    $this->redirect(route('nota.show', $payment));
                }
            });
    }

    /** Tagihan QRIS/VA yang sedang menunggu: tampilkan kode, cek status, atau batalkan. */
    protected function makeTagihanTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('tagihan')
            ->label('Lihat tagihan')
            ->button()
            ->size(ActionSize::Large)
            ->color('warning')
            ->visible(fn (WorkOrder $record): bool => $record->pendingCharge !== null)
            ->modalHeading(fn (WorkOrder $record): string => 'Tagihan '.($record->vehicle?->plate_number ?? $record->number))
            ->modalDescription(fn (WorkOrder $record): string => $record->number.' · '.$record->customer?->name)
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Cek status pembayaran')
            ->modalCancelActionLabel('Tutup')
            ->form(fn (WorkOrder $record): array => [
                Forms\Components\Placeholder::make('kode')
                    ->hiddenLabel()
                    ->content(fn () => view('filament.pages.partials.tagihan-gateway', [
                        'charge' => $record->gatewayCharges()->latest('id')->first(),
                        'sandbox' => ! config('services.midtrans.is_production'),
                    ])),
            ])
            ->extraModalFooterActions(fn (Tables\Actions\Action $action): array => [
                $action->makeModalSubmitAction('batalkan', arguments: ['batalkan' => true])
                    ->label('Batalkan tagihan')
                    ->color('danger'),
            ])
            ->action(function (WorkOrder $record, array $arguments, Tables\Actions\Action $action): void {
                $charge = $record->gatewayCharges()->pending()->latest('id')->first();

                if (! $charge) {
                    return;
                }

                if ($arguments['batalkan'] ?? false) {
                    $result = ServiceAction::run(
                        fn () => app(GatewayPaymentService::class)->cancel($charge, auth()->user()),
                        null,
                        null,
                        $action,
                    );

                    if ($result instanceof GatewayCharge) {
                        $this->afterGatewayResult($result, $action);
                    }

                    return;
                }

                $result = ServiceAction::run(
                    fn () => app(GatewayPaymentService::class)->refresh($charge),
                    null,
                    null,
                    $action,
                );

                if ($result instanceof GatewayCharge) {
                    $this->afterGatewayResult($result, $action);
                }
            });
    }

    protected function afterGatewayResult(GatewayCharge $charge, Tables\Actions\Action $action): void
    {
        if ($charge->status === GatewayStatus::Settlement && $charge->payment) {
            \Filament\Notifications\Notification::make()->success()
                ->title('Pembayaran diterima')
                ->body('Midtrans mengonfirmasi '.$charge->channel->getLabel().' sudah lunas. Nota siap dicetak.')
                ->send();

            $this->redirect(route('nota.show', $charge->payment));

            return;
        }

        if ($charge->isPending()) {
            \Filament\Notifications\Notification::make()->warning()
                ->title('Belum ada pembayaran masuk')
                ->body('Midtrans belum menerima pembayaran untuk tagihan ini. Coba cek lagi setelah pelanggan membayar.')
                ->send();

            // Modal tetap terbuka supaya kode QR / nomor VA masih terlihat
            $action->halt();

            return;
        }

        \Filament\Notifications\Notification::make()->info()
            ->title('Tagihan '.\Illuminate\Support\Str::lower($charge->status->getLabel()))
            ->body('Silakan proses bayar lagi dengan metode yang diinginkan.')
            ->send();
    }
}
