<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Paie hebdomadaire des Recruteurs (système QR Commerces) — samedi 15 h.
Schedule::command('recruteurs:payer-semaine')->weeklyOn(6, '15:00')->timezone('Africa/Abidjan');
