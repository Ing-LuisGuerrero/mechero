<?php

namespace App\Console\Commands;

use App\Actions\Teams\CreateActiveMenuBranch;
use App\Models\Team;
use App\Rules\TeamName;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateMenuBranch extends Command
{
    protected $signature = 'menu:create-branch {restaurant : Restaurant slug} {slug : Permanent branch slug} {name : Branch display name}';

    protected $description = 'Create an active branch and print its public menu link';

    public function handle(CreateActiveMenuBranch $create): int
    {
        $restaurant = Team::where('is_personal', false)->where('slug', $this->argument('restaurant'))->firstOrFail();
        $branch = $this->arguments();
        $validator = Validator::make($branch, [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', new TeamName, Rule::unique('branches')->where('restaurant_id', $restaurant->id)],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            $create->handle($restaurant, $branch['slug'], $branch['name']);
        } catch (DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info(route('menu.show', [$restaurant, $branch['slug']]));

        return self::SUCCESS;
    }
}
