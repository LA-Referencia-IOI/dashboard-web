<?php

namespace App\Providers;

use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use JeroenNoten\LaravelAdminLte\Events\BuildingMenu;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        Registered::class => [SendEmailVerificationNotification::class],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        Event::listen(BuildingMenu::class, function (BuildingMenu $event) {
            $event->menu->add('MENU');

            $event->menu->add([
                'icon' => 'fas fa-home',
                'text' => 'Home',
                'route' => 'home.index',
            ]);
            if (auth()->check() && auth()->user()->can('administer-dashboard')) {
                $event->menu->add('BLOCKCHAIN');
                $event->menu->add([
                    'icon' => 'fas fa-cubes',
                    'text' => 'Network',
                    'route' => 'blockchains.index',
                ]);
                $event->menu->add('TESTING');
                $event->menu->add([
                    'icon' => 'fas fa-server',
                    'text' => 'Server Tests',
                    'route' => 'tests.index',
                ]);
            }
            $event->menu->add('PROFILE');

            $event->menu->add([
                'icon' => 'fas fa-cogs',
                'text' => 'My profile',
                'active' => ['dashboard/settings*'],
                'route' => 'settings.index',
            ]);
        });
    }
}
