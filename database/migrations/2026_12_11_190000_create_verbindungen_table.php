<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verbindungen', function (Blueprint $table): void {
            $table->id();
            // Auf beiden Seiten dieselbe, nicht geheim.
            $table->uuid('kennung')->unique();

            // Leer = ganze Installation.
            $table->string('einheit_type', 60)->nullable();
            $table->string('einheit_id', 64)->nullable();

            $table->string('gegenstelle_produkt', 60);
            $table->string('gegenstelle_name', 120);
            $table->string('gegenstelle_adresse');
            $table->string('gegenstelle_einheit', 130)->nullable();
            $table->string('gegenstelle_einheit_name', 120)->nullable();
            $table->string('eigene_adresse');

            // {eingang: [...], ausgang: [...]} — leer heißt KEIN Zugriff.
            $table->json('wege');
            $table->json('ist_standard_fuer')->nullable();

            $table->char('eingang_hash', 64)->nullable()->unique();
            $table->char('eingang_hash_neu', 64)->nullable()->unique();
            $table->text('ausgang_schluessel')->nullable();
            $table->text('signatur_eingang')->nullable();
            $table->text('signatur_eingang_neu')->nullable();
            $table->text('signatur_ausgang')->nullable();

            $table->string('stand', 30)->index();
            $table->timestamp('gueltig_bis')->nullable();
            $table->timestamp('ausgang_ok_am')->nullable();
            $table->timestamp('eingang_am')->nullable();
            $table->string('letzter_fehler')->nullable();
            $table->string('verbunden_von')->nullable();
            $table->timestamp('getrennt_am')->nullable();
            $table->timestamps();

            $table->index(['einheit_type', 'einheit_id']);
        });

        Schema::create('verbindungs_anfragen', function (Blueprint $table): void {
            $table->id();
            $table->string('richtung', 10); // ausgehend | eingehend
            $table->char('kennung_hash', 64)->index();
            $table->char('state_hash', 64)->nullable();
            $table->char('code_hash', 64)->nullable()->unique();
            $table->text('pkce_pruefwort')->nullable();
            $table->string('pkce_summe', 64);
            $table->string('gegenstelle_adresse');
            $table->json('gegenstelle')->nullable();
            $table->string('einheit_type', 60)->nullable();
            $table->string('einheit_id', 64)->nullable();
            $table->json('wege');
            $table->string('person')->nullable();
            $table->string('person_name')->nullable();
            $table->timestamp('gueltig_bis');
            $table->timestamp('benutzt_am')->nullable();
            $table->unsignedBigInteger('verbindung_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verbindungs_anfragen');
        Schema::dropIfExists('verbindungen');
    }
};
