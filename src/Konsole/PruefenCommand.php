<?php

namespace Peppermint\SystemBridge\Konsole;

use Illuminate\Console\Command;
use Peppermint\SystemBridge\Ablauf\Pflege;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Stand;

class PruefenCommand extends Command
{
    protected $signature = 'verbindungen:pruefen';

    protected $description = 'Ruft jede aktive Verbindung einmal an und zeigt, ob sie antwortet';

    public function handle(Pflege $pflege): int
    {
        $rot = 0;

        foreach (Verbindung::query()->where('stand', Stand::Aktiv)->get() as $v) {
            try {
                $pflege->pruefe($v);
                $this->info("{$v->gegenstelle_name} ({$v->gegenstelle_adresse}): antwortet");
            } catch (VerbindungFehler $e) {
                $rot++;
                $this->error("{$v->gegenstelle_name} ({$v->gegenstelle_adresse}): {$e->getMessage()}");
            }
        }

        return $rot === 0 ? self::SUCCESS : self::FAILURE;
    }
}
