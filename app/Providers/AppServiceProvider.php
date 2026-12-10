<?php

namespace App\Providers;

use App\Listeners\BlockUnapprovedRecipients;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\StripeGateway;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * One payment gateway, bound by its interface so no endpoint names a
         * processor. App\Services\Payments\PaymentGateway says why that
         * matters here rather than being decoration.
         */
        $this->app->singleton(PaymentGateway::class, StripeGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * The last thing between a staging deployment and the real mailing
         * list. Off unless `clas.mail_allowed_domains` names a domain, so
         * production is unaffected; see the listener for why it cancels
         * rather than redirecting.
         */
        Event::listen(MessageSending::class, BlockUnapprovedRecipients::class);
    }
}
