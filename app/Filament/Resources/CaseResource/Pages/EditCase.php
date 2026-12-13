<?php

namespace App\Filament\Resources\CaseResource\Pages;

use App\Filament\Resources\CaseResource;
use App\Models\AuditEvent;
use App\Models\LegalCase;
use App\Notifications\CaseStatusUpdated;
use App\Services\DisputeService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use RuntimeException;

class EditCase extends EditRecord
{
    protected static string $resource = CaseResource::class;

    protected ?string $statusBeforeSave = null;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->statusBeforeSave = $this->record->status;

        if ($this->record->status === 'dispute') {
            unset($data['status']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->statusBeforeSave !== null && $this->statusBeforeSave !== $this->record->status) {
            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $this->record->id,
                'actor_id' => auth()->id(),
                'action' => 'case.status_changed',
                'before' => ['status' => $this->statusBeforeSave],
                'after' => ['status' => $this->record->status],
            ]);
        }

        $this->statusBeforeSave = null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('resolveDispute')
                ->label('Selesaikan Sengketa')
                ->color('danger')
                ->visible(fn (): bool => $this->record->status === 'dispute')
                ->modalHeading('Selesaikan sengketa kasus')
                ->modalDescription('Dana escrow yang tertahan akan dicairkan atau dikembalikan sesuai pilihan. Keputusan ini tercatat di audit.')
                ->modalSubmitActionLabel('Putuskan')
                ->form([
                    Forms\Components\Radio::make('resolution')
                        ->label('Keputusan')
                        ->options([
                            DisputeService::RESOLUTION_RELEASE => 'Cairkan ke ahli (komisi tetap berlaku)',
                            DisputeService::RESOLUTION_REFUND => 'Kembalikan ke client (kasus dibatalkan)',
                        ])
                        ->required(),
                    Forms\Components\Textarea::make('note')
                        ->label('Alasan keputusan')
                        ->required()
                        ->maxLength(1000),
                ])
                ->action(function (array $data, DisputeService $disputes): void {
                    try {
                        $case = $disputes->resolve(
                            $this->record,
                            auth()->user(),
                            $data['resolution'],
                            $data['note'],
                        );
                    } catch (RuntimeException $e) {
                        Notification::make()->title('Sengketa gagal diselesaikan')->body($e->getMessage())->danger()->send();

                        return;
                    }

                    $message = $data['resolution'] === DisputeService::RESOLUTION_RELEASE
                        ? "Admin menyelesaikan sengketa kasus #{$case->case_number}: dana dicairkan ke ahli. Alasan: {$data['note']}"
                        : "Admin menyelesaikan sengketa kasus #{$case->case_number}: dana dikembalikan ke client. Alasan: {$data['note']}";

                    $case->loadMissing(['client', 'expert']);
                    $case->client?->notify(new CaseStatusUpdated($case, $message));
                    $case->expert?->notify(new CaseStatusUpdated($case, $message));

                    $this->refreshFormData(['status']);

                    Notification::make()->title('Sengketa diselesaikan')->success()->send();
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
