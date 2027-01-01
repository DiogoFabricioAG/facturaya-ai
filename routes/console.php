<?php

use App\Models\CreditNote;
use App\Models\IdempotencyKey;
use App\Services\CreditNoteService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('credit-notes:verify', function (CreditNoteService $service) {
    $notes = CreditNote::query()
        ->where(fn ($query) => $query->where('status', 'unknown')->orWhere(fn ($query) => $query
            ->where('status', 'processing')
            ->where('updated_at', '<', now()->subMinutes(CreditNote::PROCESSING_MINUTES)))
            // «It does not have it», asked too soon after the delivery: it may have arrived since.
            ->orWhere(fn ($query) => $query->where('status', 'error')->whereNotNull('last_checked_at')))
        // The one asked about longest ago goes first, so those that SUNAT never settles do not starve the rest.
        ->orderByRaw('last_checked_at is not null')->orderBy('last_checked_at')->orderBy('id')
        ->get()->filter(fn (CreditNote $note): bool => $note->isUnverified())->take(50);

    foreach ($notes as $note) {
        $this->line($note->id.' '.$service->verify($note)->status);
    }
})->purpose('Consulta a SUNAT las notas de crédito cuya respuesta se perdió; nunca envía ninguna');

Schedule::command('credit-notes:verify')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => IdempotencyKey::class])->daily();
