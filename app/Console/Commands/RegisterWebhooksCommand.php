<?php

namespace App\Console\Commands;

use App\Modules\MillsSubscriptions\Services\Shopify\WebhookRegistrar;
use Illuminate\Console\Command;

/**
 * Subscribe every topic in config('shopify.webhook_topics') to the receive endpoint.
 *
 * Install does this once; a topic added later (customers/update, 2026-11-23) needs it run
 * again. Idempotent — an existing (topic, callback) subscription is left as it is.
 */
class RegisterWebhooksCommand extends Command
{
    protected $signature = 'mills:register-webhooks';

    protected $description = 'Register the app\'s Shopify webhook topics (idempotent).';

    public function handle(WebhookRegistrar $registrar): int
    {
        $results = $registrar->registerAll();

        if ($results === []) {
            $this->error('Shopify is not connected — nothing registered.');

            return self::FAILURE;
        }

        foreach ($results as $topic => $result) {
            $this->line(str_pad($topic, 20).' '.$result);
        }

        return self::SUCCESS;
    }
}
