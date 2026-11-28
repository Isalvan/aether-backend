<?php

namespace Flowt\Mail\Commands;

use Flowt\Mail\Actions\ReviewTaxKinds;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Console\Command;

class ReviewTaxKindsCommand extends Command
{
    protected $signature = 'flowt:tax:review';

    protected $description = 'Propone con la IA la marca «Renta» de los movimientos de este año y el anterior que aún no la tienen.';

    public function handle(ReviewTaxKinds $review): int
    {
        $count = 0;
        MailSettings::query()->where('enabled', true)->whereNotNull('gemini_api_key')->orderBy('user_id')
            ->each(function (MailSettings $settings) use ($review, &$count): void {
                $count += $review->execute($settings->user_id);
            });
        $this->info("Movimientos revisados para la Renta: {$count}.");

        return self::SUCCESS;
    }
}
