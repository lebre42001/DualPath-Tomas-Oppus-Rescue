<?php

namespace App\Providers;

use App\Models\IncidentReport;
use App\Models\IncidentReportAudit;
use App\Observers\AdminReportActivityObserver;
use App\Observers\CivilianReportActivityObserver;
use App\Observers\IncidentReportObserver;
use App\Services\TextAnalysisWorkerHealth;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TextAnalysisWorkerHealth::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            Queue::looping(fn (Looping $event) => app(TextAnalysisWorkerHealth::class)->heartbeat($event));
        }
        IncidentReport::observe(IncidentReportObserver::class);
        IncidentReport::observe(CivilianReportActivityObserver::class);
        IncidentReportAudit::observe(CivilianReportActivityObserver::class);
        IncidentReportAudit::observe(AdminReportActivityObserver::class);
    }
}
