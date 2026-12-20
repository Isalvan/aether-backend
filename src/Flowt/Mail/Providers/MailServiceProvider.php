<?php

namespace Flowt\Mail\Providers;

use Flowt\Mail\Actions\DisconnectGmail;
use Flowt\Mail\Clients\GeminiBankEmailParser;
use Flowt\Mail\Clients\GeminiTaxKindClassifier;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Clients\RestPubSubClient;
use Flowt\Mail\Commands\ListenBankEmailsCommand;
use Flowt\Mail\Commands\PruneBankEmailsCommand;
use Flowt\Mail\Commands\RenewGmailWatchesCommand;
use Flowt\Mail\Commands\ReviewTaxKindsCommand;
use Flowt\Mail\Commands\SyncBankEmailsCommand;
use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Contracts\PubSubClient;
use Flowt\Mail\Contracts\TaxKindClassifier;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Identity\Events\UserDeactivated;

class MailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GmailClient::class, RestGmailClient::class);
        $this->app->bind(BankEmailParser::class, GeminiBankEmailParser::class);
        $this->app->bind(TaxKindClassifier::class, GeminiTaxKindClassifier::class);
        $this->app->singleton(PubSubClient::class, RestPubSubClient::class);
    }

    public function boot(): void
    {
        Event::listen(UserDeactivated::class, function (UserDeactivated $event): void {
            $this->app->make(DisconnectGmail::class)->execute($event->userId, disableMail: true);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([SyncBankEmailsCommand::class, PruneBankEmailsCommand::class, RenewGmailWatchesCommand::class, ListenBankEmailsCommand::class, ReviewTaxKindsCommand::class]);
        }
    }
}
