<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Filament\Resources\CandidateResource\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use Lunar\Admin\Support\Pages\BaseListRecords;
use Thayron\LunarCjDropshipping\Actions\AddCandidateFromLink;
use Thayron\LunarCjDropshipping\Filament\Resources\CandidateResource;
use Throwable;

class ListCandidates extends BaseListRecords
{
    protected static string $resource = CandidateResource::class;

    protected function getDefaultHeaderActions(): array
    {
        return [
            Action::make('addFromLink')
                ->label(__('lunar-cjdropshipping::admin.candidates.actions.add_from_link'))
                ->icon('heroicon-o-link')
                ->form([
                    TextInput::make('url')
                        ->label(__('lunar-cjdropshipping::admin.candidates.fields.url'))
                        ->placeholder('https://cjdropshipping.com/product/...')
                        ->url()
                        ->required(),
                ])
                ->action(function (array $data, AddCandidateFromLink $add): void {
                    try {
                        $candidate = $add->handle((string) $data['url']);
                    } catch (InvalidArgumentException) {
                        Notification::make()
                            ->title(__('lunar-cjdropshipping::admin.candidates.errors.invalid_url'))
                            ->danger()
                            ->send();

                        return;
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title(__('lunar-cjdropshipping::admin.candidates.errors.load_failed', ['message' => $exception->getMessage()]))
                            ->danger()
                            ->send();

                        return;
                    }

                    if ($candidate === null) {
                        Notification::make()
                            ->title(__('lunar-cjdropshipping::admin.candidates.errors.already'))
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('lunar-cjdropshipping::admin.candidates.actions.added'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
