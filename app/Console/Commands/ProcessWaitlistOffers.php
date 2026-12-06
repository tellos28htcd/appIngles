<?php

namespace App\Console\Commands;

use App\Actions\Agenda\WaitlistOffers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Cada minuto: avisa los lugares ofrecidos que ya abrieron y vence los que no se contestaron a tiempo. */
#[Signature('agenda:waitlist-offers')]
#[Description('Avisa y vence los lugares ofrecidos desde la lista de espera')]
class ProcessWaitlistOffers extends Command
{
    public function handle(WaitlistOffers $offers): int
    {
        $result = $offers->process();
        $this->info(__('Avisadas: :notified · Vencidas: :expired', $result));

        return self::SUCCESS;
    }
}
