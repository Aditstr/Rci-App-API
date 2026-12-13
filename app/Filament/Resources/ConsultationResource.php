<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ConsultationResource\Pages;
use App\Models\LegalCase;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only consultation oversight. Chat, attachments, wallet, escrow,
 * bank accounts, and credentials are never exposed here.
 */
class ConsultationResource extends Resource
{
    protected static ?string $model = LegalCase::class;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationGroup = 'Layanan Pengguna';

    protected static ?string $navigationLabel = 'Konsultasi';

    protected static ?string $modelLabel = 'Konsultasi';

    protected static ?string $pluralModelLabel = 'Konsultasi';

    protected static ?string $slug = 'consultations';

    protected static ?string $recordTitleAttribute = 'public_ref';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->isAdmin() && $user->is_active);
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereNotNull('consultation_status')
            ->with([
                'client',
                'consultationAssignments' => fn ($query) => $query->orderBy('assigned_at'),
                'consultationAssignments.paralegal',
                'consultationAssignments.honorarium',
                'auditEvents' => fn ($query) => $query->orderBy('created_at'),
                'auditEvents.actor',
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Ringkasan Konsultasi')
                ->schema([
                    Infolists\Components\TextEntry::make('public_ref')->label('Referensi Konsultasi')->copyable(),
                    Infolists\Components\TextEntry::make('consultation_status')
                        ->label('Status Konsultasi')
                        ->badge()
                        ->color(fn (string $state): string => match ($state) {
                            LegalCase::CONSULTATION_QUEUED => 'gray',
                            LegalCase::CONSULTATION_ASSIGNED => 'info',
                            LegalCase::CONSULTATION_IN_PROGRESS => 'primary',
                            LegalCase::CONSULTATION_COMPLETED => 'success',
                            LegalCase::CONSULTATION_CANCELLED => 'danger',
                            default => 'gray',
                        }),
                    Infolists\Components\TextEntry::make('category')->label('Kategori')->badge(),
                    Infolists\Components\TextEntry::make('title')->label('Judul')->columnSpanFull(),
                    Infolists\Components\TextEntry::make('client.name')->label('Klien')->placeholder('—'),
                    Infolists\Components\TextEntry::make('client.role')->label('Peran Klien')->placeholder('—'),
                    Infolists\Components\TextEntry::make('consultation_consent_version')->label('Versi Persetujuan')->placeholder('—'),
                ])->columns(2),

            Infolists\Components\Section::make('Waktu Penting')
                ->schema([
                    Infolists\Components\TextEntry::make('created_at')->label('Diajukan')->dateTime('d M Y H:i'),
                    Infolists\Components\TextEntry::make('consultation_started_at')->label('Dimulai')->dateTime('d M Y H:i')->placeholder('Belum dimulai'),
                    Infolists\Components\TextEntry::make('consultation_completed_at')->label('Diselesaikan')->dateTime('d M Y H:i')->placeholder('Belum selesai'),
                ])->columns(3),

            Infolists\Components\Section::make('Penugasan Paralegal')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('consultationAssignments')
                        ->label('Riwayat Penugasan')
                        ->placeholder('Belum ada penugasan')
                        ->schema([
                            Infolists\Components\TextEntry::make('paralegal.name')->label('Paralegal')->placeholder('Akun dihapus'),
                            Infolists\Components\TextEntry::make('status')
                                ->label('Status Penugasan')
                                ->badge()
                                ->color(fn (string $state): string => match ($state) {
                                    'active' => 'primary',
                                    'completed' => 'success',
                                    'released' => 'danger',
                                    default => 'gray',
                                }),
                            Infolists\Components\TextEntry::make('assigned_at')->label('Ditugaskan')->dateTime('d M Y H:i'),
                            Infolists\Components\TextEntry::make('released_at')->label('Dilepas')->dateTime('d M Y H:i')->placeholder('—'),
                            Infolists\Components\TextEntry::make('release_reason')->label('Alasan Lepas')->placeholder('—'),
                            Infolists\Components\TextEntry::make('honorarium.status')->label('Status Honorarium')->badge()->placeholder('Belum ada'),
                            Infolists\Components\TextEntry::make('honorarium.period')->label('Periode')->placeholder('—'),
                        ])->columns(2),
                ]),

            Infolists\Components\Section::make('Jejak Audit')
                ->schema([
                    Infolists\Components\RepeatableEntry::make('auditEvents')
                        ->label('Peristiwa Audit')
                        ->placeholder('Belum ada peristiwa audit')
                        ->schema([
                            Infolists\Components\TextEntry::make('action')->label('Aksi'),
                            Infolists\Components\TextEntry::make('reason_code')->label('Kode Alasan')->placeholder('—'),
                            Infolists\Components\TextEntry::make('actor.name')->label('Aktor')->placeholder('Sistem'),
                            Infolists\Components\TextEntry::make('created_at')->label('Waktu')->dateTime('d M Y H:i'),
                        ])->columns(2),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('public_ref')
                    ->label('Referensi')
                    ->searchable()
                    ->copyable(),
                Tables\Columns\TextColumn::make('consultation_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        LegalCase::CONSULTATION_QUEUED => 'gray',
                        LegalCase::CONSULTATION_ASSIGNED => 'info',
                        LegalCase::CONSULTATION_IN_PROGRESS => 'primary',
                        LegalCase::CONSULTATION_COMPLETED => 'success',
                        LegalCase::CONSULTATION_CANCELLED => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')->label('Kategori')->badge()->sortable(),
                Tables\Columns\TextColumn::make('title')->label('Judul')->limit(50)->searchable(),
                Tables\Columns\TextColumn::make('client.name')->label('Klien')->searchable(),
                Tables\Columns\TextColumn::make('created_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('consultation_status')->label('Status')->options([
                    LegalCase::CONSULTATION_QUEUED => 'Antre',
                    LegalCase::CONSULTATION_ASSIGNED => 'Ditugaskan',
                    LegalCase::CONSULTATION_IN_PROGRESS => 'Berjalan',
                    LegalCase::CONSULTATION_COMPLETED => 'Selesai',
                    LegalCase::CONSULTATION_CANCELLED => 'Dibatalkan',
                ]),
                Tables\Filters\SelectFilter::make('category')->label('Kategori'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Lihat'),
            ])
            ->bulkActions([]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListConsultations::route('/'),
            'view' => Pages\ViewConsultation::route('/{record}'),
        ];
    }
}
