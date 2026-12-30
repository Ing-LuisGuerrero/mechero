<?php

use App\Actions\Teams\CreateTeam;
use App\Data\RoleDefinition;
use App\Enums\AccessPermission;
use App\Enums\PermissionScope;
use App\Enums\RoleTemplate;
use App\Models\Branch;
use App\Models\ServiceTerminal;
use App\Models\Team;
use App\Models\User;
use App\Services\EmployeeInvitations;
use App\Services\RoleAdministration;
use App\Services\ServicePinStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Tests\Support\PasskeyAuthenticator;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || ! getenv('MECHERO_BROWSER_DATABASE')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== getenv('MECHERO_BROWSER_DATABASE')) {
    throw new RuntimeException('Browser fixtures require the runner-owned disposable SQLite database.');
}

Team::query()->where('name', 'Test restaurant')->sole()->forceFill(['currency' => 'MXN'])->save();
User::factory()->create(['email' => 'idle@example.test']);
User::factory()->create(['email' => 'blocked-deletion@example.test']);
app(CreateTeam::class)->handle(User::factory()->create(['email' => 'password-change@example.test', 'name' => 'Julia Mora']), 'Casa Rosa');
User::factory()->unverified()->create(['email' => 'unverified@example.test']);
app(CreateTeam::class)->handle(User::factory()->create(['email' => 'profile@example.test']), 'Casa Lima', 'casa-lima', 'centro');
app(CreateTeam::class)->handle(User::factory()->create(['email' => 'hours@example.test']), 'Casa Miel', 'casa-miel', 'centro');
User::factory()->create(['email' => 'founder@example.test']);

$launch = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'launch@example.test']), 'Casa Nopal', 'casa-nopal', 'centro');
$dining = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'tables@example.test']), 'Casa Olivo', 'casa-olivo', 'centro');
$kitchen = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'areas@example.test']), 'Casa Pino', 'casa-pino', 'centro');
$cafe = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'assignments@example.test']), 'Casa Cedro', 'casa-cedro', 'centro');
$patio = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'names@example.test']), 'Casa Laurel', 'casa-laurel', 'centro');
$garden = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'zones@example.test']), 'Casa Roble', 'casa-roble', 'centro');
$terrace = app(CreateTeam::class)->handle(User::factory()->create(['email' => 'capacity@example.test']), 'Casa Palma', 'casa-palma', 'centro');
$mirtoOwner = User::factory()->create(['email' => 'closure@example.test', 'name' => 'Rosa Vidal']);
$mirto = app(CreateTeam::class)->handle($mirtoOwner, 'Casa Mirto', 'casa-mirto', 'centro');
$azaharOwner = User::factory()->create(['email' => 'withdrawal@example.test', 'name' => 'Elena Ruiz']);
$azahar = app(CreateTeam::class)->handle($azaharOwner, 'Casa Azahar', 'casa-azahar', 'centro');
$lead = User::factory()->create(['email' => 'terminal@example.test', 'name' => 'Inés Luna']);
$terminalRestaurant = app(CreateTeam::class)->handle($lead, 'Casa Cobre', 'casa-cobre', 'centro');
$centro = $terminalRestaurant->branches()->sole();
$terminalRestaurant->renameBranch($centro, 'Centro');
$centro->selectServiceModes(true, true);
$zone = $centro->zones()->make();
$zone->saveDraft($centro, 'Patio');
$zone->confirmDraft($centro, false);
foreach ([['10', 6], ['2', 3], ['Window', null]] as [$name, $capacity]) {
    $draft = $centro->tables()->make();
    $draft->saveDraft($centro, $name, $capacity);
    $table = $centro->applyInitialTable($draft->id);
    if ($capacity !== null) {
        $table->saveZoneDraft($centro, $zone->id);
        $table->confirmZoneDraft($centro, false);
    }
}
$centro->forceFill(['takeaway' => true, 'is_active' => true, 'resource_period_started_at' => now()])->save();
$kitchen->branches()->sole()->forceFill(['takeaway' => true])->save();
$terrace->branches()->sole()->selectServiceModes(true, false);
foreach ([$launch, $dining, $kitchen, $cafe, $patio, $garden, $terrace, $terminalRestaurant, $mirto, $azahar] as $restaurant) {
    $restaurant->forceFill(['country' => 'MX', 'currency' => 'MXN', 'language' => 'es', 'date_format' => 'DD/MM/YYYY', 'clock' => '24'])->save();
    $restaurant->branches()->sole()->forceFill([
        'time_zone' => 'America/Monterrey', 'location' => ['city' => 'Monterrey', 'address' => 'Mercado del Norte, stall 12'],
        'weekly_hours' => array_fill_keys(Branch::WEEKDAYS, ['mode' => 'all_day', 'periods' => []]),
    ])->save();
    $water = $restaurant->products()->create(['name' => 'Water', 'price' => '0', 'currency' => 'MXN', 'category_id' => $restaurant->categories()->create(['name' => 'Drinks'])->id]);
    $water->publish($water->draftRevision());
}
$burger = $terminalRestaurant->products()->create(['name' => 'Burger', 'price' => '120', 'currency' => 'MXN', 'category_id' => $terminalRestaurant->categories()->create(['name' => 'Food'])->id]);
$burger->publish($burger->draftRevision());
$bottle = $terminalRestaurant->products()->where('name', 'Water')->sole();
$bottle->update(['requires_preparation' => false, 'price' => '10']);
$bottle->publish($bottle->draftRevision());
foreach (['Citrus salad' => '95', 'Espresso' => '45', 'Lemonade' => '55', 'Chocolate cake' => '95'] as $name => $price) {
    $product = $terminalRestaurant->products()->create(['name' => $name, 'price' => $price, 'currency' => 'MXN', 'category_id' => in_array($name, ['Espresso', 'Lemonade']) ? $bottle->category_id : $burger->category_id]);
    $product->publish($product->draftRevision());
}
foreach (['Kitchen' => 'Burger', 'Bar' => 'Lemonade'] as $name => $dish) {
    $station = $centro->workAreas()->make();
    $station->forceFill(['effective' => ['name' => $name, 'active' => true], 'applied_at' => now()])->save();
    $centro->areaAssignments()->make()->forceFill([
        'restaurant_id' => $terminalRestaurant->id, 'area_id' => $station->id,
        'product_id' => $terminalRestaurant->products()->where('name', $dish)->sole()->id, 'applied_at' => now(),
    ])->save();
}
foreach ([$mirto, $azahar] as $restaurant) {
    $restaurant->branches()->sole()->forceFill(['takeaway' => true, 'is_active' => true, 'resource_period_started_at' => now()])->save();
    $restaurant->createPendingBranch('plaza', 'Plaza');
}
$counter = $cafe->branches()->sole();
$counter->selectServiceModes(false, true);
foreach (['Bar', 'Kitchen'] as $name) {
    $station = $counter->workAreas()->make();
    $station->saveDraft($counter, $name, true);
    $station->applyInitial($counter);
}
foreach (['Café de olla', 'Chilaquiles', 'Horchata'] as $name) {
    $cafe->products()->create(compact('name'));
}
foreach ([$dining, $patio, $garden] as $restaurant) {
    $diningRoom = $restaurant->branches()->sole();
    $diningRoom->forceFill(['table_service' => true, 'is_active' => true, 'resource_period_started_at' => now()->subDays(2)])->save();
    $diningRoom->tables()->create(['name' => 'Terrace 2'])->forceFill(['is_active' => true, 'applied_at' => now()->subDays(2)])->save();
}
$patio->branches()->sole()->tables()->create(['name' => 'Window 4'])->forceFill(['is_active' => true, 'applied_at' => now()->subDays(2)])->save();

$manager = User::factory()->create(['email' => 'resume@example.test', 'name' => 'Julia Mora']);
app(CreateTeam::class)->handle($manager, 'Casa Azul');
$employer = User::factory()->create(['email' => 'employer@example.test', 'name' => 'Leo Reyes']);
$shop = app(CreateTeam::class)->handle($employer, 'Casa Sol');
$shop->members()->attach($manager);
$definition = new RoleDefinition($shop->id, 'Manager', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant);
$roles = app(RoleAdministration::class);
$role = $roles->create($shop, $employer, $definition, $definition->revision(), (string) Str::uuid());
$roles->assign($shop, $employer, $manager, $role);

foreach ([$mirto, $azahar] as $restaurant) {
    $definition = new RoleDefinition($restaurant->id, 'Floor', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
    $floor = $roles->create($restaurant, $restaurant->owner, $definition, $definition->revision(), (string) Str::uuid());
    foreach (['Lina Ortiz', 'Mateo Cruz'] as $name) {
        $employee = User::factory()->create(compact('name'));
        $restaurant->members()->attach($employee);
        $roles->assign($restaurant, $restaurant->owner, $employee, $floor);
    }
    if ($restaurant->is($azahar)) {
        app(EmployeeInvitations::class)->issue($azahar, $azaharOwner, 'staff@example.test', $floor->id, (string) Str::uuid());
    }
}

$personal = User::factory()->create(['email' => 'service@example.test']);
$location = app(CreateTeam::class)->handle($personal, 'Casa Verde');
foreach (['Centro', 'Mirador'] as $name) {
    $location->branches()->create(['name' => $name, 'slug' => Str::slug($name), 'is_active' => true]);
}
$other = app(CreateTeam::class)->handle($personal, 'Casa Roja');
$other->branches()->create(['name' => 'Plaza', 'slug' => 'plaza', 'is_active' => true]);

$pins = app(ServicePinStore::class);
$pins->replace($terminalRestaurant->memberships()->sole(), '731905');
$definition = new RoleDefinition($terminalRestaurant->id, 'Floor', RoleTemplate::ServiceAccess, PermissionScope::AllBranches);
$floor = $roles->create($terminalRestaurant, $lead, $definition, $definition->revision(), (string) Str::uuid());
foreach (['Alma Vidal' => '047293', 'Ana López' => '385107', 'Carlos Díaz' => '689204', 'Mario Cruz' => null] as $name => $pin) {
    $person = User::factory()->create(['name' => $name, 'email' => Str::slug($name).'@example.test']);
    $employment = $terminalRestaurant->memberships()->create(['user_id' => $person->id]);
    $roles->assign($terminalRestaurant, $lead, $person, $floor);
    if ($name === 'Ana López') {
        $definition = new RoleDefinition($terminalRestaurant->id, 'Floor reader', RoleTemplate::CustomService, [
            AccessPermission::ViewFloor->value => ['scope' => PermissionScope::NamedBranches->value, 'branches' => [$centro->id]],
        ]);
        $reader = $roles->create($terminalRestaurant, $lead, $definition, $definition->revision(), (string) Str::uuid());
        $roles->assign($terminalRestaurant, $lead, $person, $reader);
    }
    if ($name === 'Mario Cruz') {
        foreach (['Waiter' => ['floor:view', 'bills:open', 'orders:take'], 'Bill reader' => ['bills:view']] as $title => $permissions) {
            $definition = new RoleDefinition($terminalRestaurant->id, $title, RoleTemplate::CustomService, array_fill_keys(
                $permissions, ['scope' => PermissionScope::NamedBranches->value, 'branches' => [$centro->id]],
            ));
            $role = $roles->create($terminalRestaurant, $lead, $definition, $definition->revision(), (string) Str::uuid());
            $roles->assign($terminalRestaurant, $lead, $person, $role);
        }
    }
    if ($pin !== null) {
        $pins->replace($employment, $pin);
    }
}

$owner = User::factory()->create(['email' => 'directory@example.test', 'name' => 'Rosa López']);
$restaurant = app(CreateTeam::class)->handle($owner, 'Casa Norte');
$branch = $restaurant->branches()->create(['name' => 'Centro', 'slug' => 'centro']);
foreach (['Front counter', 'Dining room'] as $name) {
    ServiceTerminal::forceCreate(['branch_id' => $branch->id, 'name' => $name, 'authorized_at' => now(), 'credential_hash' => hash('sha256', random_bytes(32))]);
}
foreach ([
    ['Elena Díaz', 'Floor team', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$branch->id]],
    ['Marco Ruiz', 'Floor team', RoleTemplate::ServiceAccess, PermissionScope::AllBranches, []],
    ['Lucía Pérez', 'People lead', RoleTemplate::EmployeeAdministrator, PermissionScope::Restaurant, []],
    ['Ana Cruz', 'Shift lead', RoleTemplate::TerminalAdministrator, PermissionScope::AllBranches, []],
] as [$name, $title, $template, $scope, $branches]) {
    $employee = User::factory()->create(['name' => $name]);
    $restaurant->members()->attach($employee);
    $definition = new RoleDefinition($restaurant->id, $title, $template, $scope, $branches);
    $role = $roles->create($restaurant, $owner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($restaurant, $owner, $employee, $role);
}
$restaurant->members()->updateExistingPivot($employee, ['status' => 'inactive']);
$employee->update(['email' => 'ana@example.test']);

$recipient = User::factory()->create(['email' => 'recipient@example.test']);
$cafe = app(CreateTeam::class)->handle($owner, 'Café Sur');
$definition = new RoleDefinition($cafe->id, 'Floor team', RoleTemplate::ServiceAccess, PermissionScope::AllBranches, []);
$role = $roles->create($cafe, $owner, $definition, $definition->revision(), (string) Str::uuid());
app(EmployeeInvitations::class)->issue($cafe, $owner, $recipient->email, $role->id, (string) Str::uuid());
$patio = $cafe->branches()->create(['name' => 'Patio', 'slug' => 'cafe-patio']);
$definition = new RoleDefinition($cafe->id, 'Patio team', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$patio->id]);
$roles->create($cafe, $owner, $definition, $definition->revision(), (string) Str::uuid());
$terrace = $cafe->branches()->create(['name' => 'Terrace', 'slug' => 'terrace']);
$definition = new RoleDefinition($cafe->id, 'Terrace team', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$terrace->id]);
$terraceRole = $roles->create($cafe, $owner, $definition, $definition->revision(), (string) Str::uuid());
app(EmployeeInvitations::class)->issue($cafe, $owner, 'terrace@example.test', $terraceRole->id, (string) Str::uuid());
$outdoor = User::factory()->create(['name' => 'Eva Luna']);
$cafe->members()->attach($outdoor);
$garden = $cafe->branches()->create(['name' => 'Garden', 'slug' => 'garden', 'is_active' => true]);
$definition = new RoleDefinition($cafe->id, 'Outdoor team', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$terrace->id, $garden->id]);
$outdoorRole = $roles->create($cafe, $owner, $definition, $definition->revision(), (string) Str::uuid());
$roles->assign($cafe, $owner, $outdoor, $outdoorRole);
$roles->assign($cafe, $owner, $outdoor, $terraceRole);
$terrace->forceFill(['closed_at' => now()])->save();
$returning = User::factory()->create(['name' => 'Inés Mora', 'email' => 'returning@example.test']);
$cafe->members()->attach($returning, ['status' => 'inactive']);
$departing = User::factory()->create(['name' => 'Alma Reyes', 'email' => 'leaving@example.test']);
$cafe->members()->attach($departing, ['status' => 'inactive']);
$restaurant->members()->attach($departing);
$deleting = User::factory()->create(['name' => 'Sonia Ríos', 'email' => 'deleting@example.test']);
$shop->members()->attach($deleting);
$other->members()->attach($deleting, ['status' => 'inactive']);

foreach (['cancel', 'stale', 'ordering', 'uncertain', 'totp', 'passkey', 'termination', 'both-areas'] as $name) {
    $user = User::factory()->create([
        'email' => $name.'@example.test',
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['browser-recovery-code'])),
    ]);
    if ($name === 'ordering') {
        app(CreateTeam::class)->handle($user, 'Casa Nube', 'casa-nube');
    }
    if ($name === 'termination') {
        $shop = app(CreateTeam::class)->handle($user, 'Café Luna');
        $shop->members()->attach(User::factory()->create(['name' => 'Sofia Díaz']));
    }
    if ($name === 'passkey') {
        $authenticator = new PasskeyAuthenticator($user);
        file_put_contents(dirname(getenv('MECHERO_BROWSER_DATABASE')).'/passkey.json', json_encode(
            $authenticator->virtualAuthenticatorCredential('localhost'), JSON_THROW_ON_ERROR,
        ));
    }
}

$readerOwner = User::factory()->create(['email' => 'floor-owner@example.test']);
$venue = app(CreateTeam::class)->handle($readerOwner, 'Casa Lirio', 'casa-lirio', 'north');
$venue->renameBranch($venue->branches()->sole(), 'North');
$south = $venue->createPendingBranch('south', 'South');
$venue->members()->attach(User::factory()->create(['name' => 'Ana Cruz']));
$entry = new RoleDefinition($venue->id, 'South entry', RoleTemplate::ServiceAccess, PermissionScope::NamedBranches, [$south->id]);
$roles->create($venue, $readerOwner, $entry, $entry->revision(), (string) Str::uuid());

$matrixOwner = User::factory()->create(['name' => 'Flora Reyes', 'email' => 'matrix-owner@example.test']);
$venue = app(CreateTeam::class)->handle($matrixOwner, 'Casa Flora', 'casa-flora', 'north');
$north = $venue->branches()->sole();
$venue->renameBranch($north, 'North');
foreach (['West', 'Centro', 'Garden'] as $name) {
    $venue->createPendingBranch(strtolower($name), $name);
}
$south = $venue->createPendingBranch('south', 'South');
$ana = User::factory()->create(['name' => 'Ana Cruz']);
$venue->members()->attach($ana);
$venue->members()->attach(User::factory()->create(['name' => 'Leo Soto']));
foreach ([
    new RoleDefinition($venue->id, 'Entry', RoleTemplate::ServiceAccess, PermissionScope::AllBranches),
    new RoleDefinition($venue->id, 'Reader', RoleTemplate::CustomService, ['floor:view' => ['scope' => 'named_branches', 'branches' => [$north->id, $south->id]]]),
    new RoleDefinition($venue->id, 'Reader', RoleTemplate::CustomService, ['floor:view' => ['scope' => 'named_branches', 'branches' => [$north->id]]]),
    new RoleDefinition($venue->id, 'Assigned history', RoleTemplate::CustomService, ['bills:view-own-history' => ['scope' => 'named_branches', 'branches' => [$north->id, $south->id]]]),
    new RoleDefinition($venue->id, 'North lead', RoleTemplate::CustomService, ['bills:view-any-history' => ['scope' => 'named_branches', 'branches' => [$north->id]]]),
] as $definition) {
    $role = $roles->create($venue, $matrixOwner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($venue, $matrixOwner, $ana, $role);
}
$venue->createPendingBranch('patio', 'Patio');
$venue->members()->attach(User::factory()->create(['name' => str_repeat('Alexandra ', 25).'Reyes']));
$longRole = new RoleDefinition($venue->id, str_repeat('Floor ', 15).'Supervisor', RoleTemplate::CustomService, ['floor:view' => ['scope' => 'named_branches', 'branches' => [$north->id]]]);
$roles->create($venue, $matrixOwner, $longRole, $longRole->revision(), (string) Str::uuid());

$venue->members()->attach(User::factory()->create(['name' => 'Eva Mora']));
$nora = User::factory()->create(['name' => 'Nora Ruiz']);
$venue->members()->attach($nora);
$northOnly = ['scope' => 'named_branches', 'branches' => [$north->id]];
foreach ([
    'Table server' => ['floor:view' => $northOnly, 'bills:view-own-history' => $northOnly],
    'History lead' => ['service:access' => $northOnly, 'bills:view-any-history' => $northOnly],
] as $name => $grants) {
    $definition = new RoleDefinition($venue->id, $name, RoleTemplate::CustomService, $grants);
    $role = $roles->create($venue, $matrixOwner, $definition, $definition->revision(), (string) Str::uuid());
    $roles->assign($venue, $matrixOwner, $nora, $role);
}

$reader = User::factory()->create(['name' => 'Carlos Díaz', 'email' => 'queue@example.test']);
$venue = app(CreateTeam::class)->handle($reader, 'Casa Oliva', 'casa-oliva', 'centro');
$branch = $venue->branches()->sole();
$venue->renameBranch($branch, 'Centro');
foreach (['Kitchen', 'Bar', 'Bar', 'General preparation'] as $name) {
    $area = $branch->workAreas()->make();
    $area->saveDraft($branch, $name, true);
    $area->applyInitial($branch);
}
$branch->forceFill(['is_active' => true, 'takeaway' => true])->save();
$definition = new RoleDefinition($venue->id, 'Station reader', RoleTemplate::CustomService, [
    'tickets:view' => ['scope' => 'named_branches', 'branches' => [$branch->id], 'stations' => $branch->fresh()->ticketStations()],
]);
$role = $roles->create($venue, $reader, $definition, $definition->revision(), (string) Str::uuid());
$roles->assign($venue, $reader, $reader, $role);

$owner = User::factory()->create(['name' => 'Mar Ortiz', 'email' => 'approval-owner@example.test']);
$venue = app(CreateTeam::class)->handle($owner, 'Casa Nogal', 'casa-nogal', 'centro');
$branch = $venue->branches()->sole();
$venue->renameBranch($branch, 'Centro');
$venue->createPendingBranch('north', 'North');
$waiter = User::factory()->create(['name' => 'Leo Campos']);
$venue->members()->attach($waiter);
$venue->members()->attach(User::factory()->create(['name' => 'Nora Ríos']), ['status' => 'inactive']);
$definition = new RoleDefinition($venue->id, 'Waiter', RoleTemplate::CustomService, [
    'bills:update-guests' => ['level' => 'requires_approval', 'scope' => 'all_branches', 'branches' => []],
]);
$role = $roles->create($venue, $owner, $definition, $definition->revision(), (string) Str::uuid());
$roles->assign($venue, $owner, $waiter, $role);
$definition = new RoleDefinition($venue->id, 'Direct edits', RoleTemplate::CustomService, [
    'bills:update-guests' => ['scope' => 'named_branches', 'branches' => [$branch->id]],
]);
$roles->create($venue, $owner, $definition, $definition->revision(), (string) Str::uuid());
