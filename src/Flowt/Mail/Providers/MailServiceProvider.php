<?php

namespace Flowt\Mail\Providers;

use Flowt\Mail\Clients\GeminiBankEmailParser;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Commands\PruneBankEmailsCommand;
use Flowt\Mail\Commands\SyncBankEmailsCommand;
use Flowt\Mail\Contracts\BankEmailParser;
use Flowt\Mail\Contracts\GmailClient;
use Illuminate\Support\ServiceProvider;

class MailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GmailClient::class, RestGmailClient::class);
        $this->app->bind(BankEmailParser::class, GeminiBankEmailParser::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncBankEmailsCommand::class, PruneBankEmailsCommand::class]);
        }
    }
}
