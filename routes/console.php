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
    $notes = CreditNote::query()->whereIn('status', ['processing', 'unknown'])->orderBy('updated_at')->limit(50)->get()
        ->filter(fn (CreditNote $note): bool => $note->isUnverified());

    foreach ($notes as $note) {
        $this->line($note->id.' '.$service->verify($note)->status);
    }
})->purpose('Consulta a SUNAT las notas de crédito cuya respuesta se perdió; nunca envía ninguna');

Schedule::command('credit-notes:verify')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => IdempotencyKey::class])->daily();
