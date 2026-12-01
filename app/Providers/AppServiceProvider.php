<?php

namespace App\Providers;

use App\Models\CategoryGroup;
use App\Models\Category;
use App\Models\MachineCategory;
use App\Models\LocationCategory;
use App\Models\Location;
use App\Models\Machine;
use App\Models\Equipment;
use App\Models\Tool;
use App\Models\GasMeasurement;
use App\Models\GasMeasurementDetail;
use App\Models\Tools;
use App\Models\ToolsMachine;
use App\Models\DailyUse;
use App\Models\CategoryTools;
use App\Models\CategoryGroupTools;

use App\Observers\CategoryGroupObserver;
use App\Observers\CategoryObserver;
use App\Observers\MachineCategoryObserver;
use App\Observers\LocationCategoryObserver;
use App\Observers\LocationObserver;
use App\Observers\MachineObserver;
use App\Observers\EquipmentObserver;
use App\Observers\ToolObserver;
use App\Observers\ToolsMachineObserver;
use App\Observers\GasMeasurementObserver;
use App\Observers\GasMeasurementDetailObserver;
use App\Observers\DailyUseObserver;

use App\Listeners\RegistrarInicioSesion;
use App\Listeners\RegistrarCierreSesion;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use App\Services\Auditoria;
use App\Support\Roles;

use App\Dashboard\DashboardService;
use App\Dashboard\Sections\{
    ActivitySection, ConsumablesSection, DailyUsageSection, EquipmentsConsumablesSection,
    EquipmentsNonConsumablesSection, GasesSection, LocationsSection, MachinesSection,
    NonConsumablesSection
};

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //REGISTRAR SECCIONES DEL DASHBOARD LOL XD, CON ESTO SE PUEDE HACER UN IDENTIFICADOR PARA QUE EL DASHBOARD SERVICE PUEDA OBTENER TODAS LAS SECCIONES
        $this->app->tag([
        MachinesSection::class,
        EquipmentsConsumablesSection::class,
        EquipmentsNonConsumablesSection::class,
        ConsumablesSection::class,
        NonConsumablesSection::class,
        ActivitySection::class,
        DailyUsageSection::class,
        LocationsSection::class,
        GasesSection::class,
    ], 'dashboard.sections');
    //hace que se cree un solo servicio por petición. No guarda estado entre peticiones, así que es seguro.
    $this->app->singleton(
        DashboardService::class,
        fn ($app) => new DashboardService($app->tagged('dashboard.sections')),
    );
    }

    public function boot(): void
    {
        // El Superadministrador tiene acceso completo: cualquier permiso le da "sí"
        Gate::before(fn ($user, $ability) => Roles::esSuperadmin($user) ? true : null);

        // Historial de cambios de todos los usuarios (vista tipo ramas en el panel de administración)
        Auditoria::escucharEventos();

        CategoryGroup::observe(CategoryGroupObserver::class);
        Category::observe(CategoryObserver::class);
        MachineCategory::observe(MachineCategoryObserver::class);
        LocationCategory::observe(LocationCategoryObserver::class);
        Location::observe(LocationObserver::class);
        Machine::observe(MachineObserver::class);
        Equipment::observe(EquipmentObserver::class);
        Tool::observe(ToolObserver::class);
        GasMeasurement::observe(GasMeasurementObserver::class);
        GasMeasurementDetail::observe(GasMeasurementDetailObserver::class);
        DailyUse::observe(DailyUseObserver::class);
        Tools::observe(ToolObserver::class);
        ToolsMachine::observe(ToolsMachineObserver::class);
        // Las pantallas de herramientas usan estos modelos (mismas tablas que Category y CategoryGroup)
        CategoryTools::observe(CategoryObserver::class);
        CategoryGroupTools::observe(CategoryGroupObserver::class);
    }
}