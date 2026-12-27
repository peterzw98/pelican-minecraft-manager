<?php

namespace MinecraftManager;

use App\Contracts\Plugins\HasPluginSettings;
use App\Helpers\ProcessEnv;
use App\Models\Egg;
use App\Traits\EnvironmentWriterTrait;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\{Select, TextInput, Toggle};
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use MinecraftManager\Filament\Server\Pages\{GameSettings, Modpacks, Mods, Overview, Players, Plugins, Software};

final class MinecraftManagerPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'minecraft-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->tenantMiddleware([OpenOverview::class])->pages([Overview::class, Plugins::class, Mods::class, Modpacks::class, Software::class, GameSettings::class, Players::class]);
        }
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        $eggs = array_keys($this->eggs());

        return [
            // Eggs that were deleted or lost their tag have no effect and cannot be shown.
            'eggs' => array_map(fn ($uuids) => array_values(array_intersect($uuids, $eggs)), config('minecraft-manager.eggs')),
            'curseforge_key' => config('minecraft-manager.curseforge.key'),
            'images' => config('minecraft-manager.images'),
        ];
    }

    public function getSettingsForm(): array
    {
        $eggs = $this->eggs();
        $selects = [];
        $name = fn (string $kind) => LoaderProfiles::KINDS[$kind]['name'] ?? trans('minecraft-manager::strings.config.misc');
        foreach (config('minecraft-manager.egg_variables') as $kind => $variable) {
            $locked = $this->locked($variable);
            $selects[] = Select::make("eggs.$kind")
                ->label($name($kind))
                ->helperText($locked ? trans('minecraft-manager::strings.config.locked') : ($kind === 'misc' ? trans('minecraft-manager::strings.config.misc_help') : null))
                ->options($eggs)
                ->multiple()
                ->searchable()
                ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get, $kind, $name) {
                    foreach (array_keys(LoaderProfiles::KINDS) as $other) {
                        if ($other !== $kind && array_intersect((array) $value, $get("eggs.$other") ?? [])) {
                            $fail(trans('minecraft-manager::strings.config.egg_twice', ['name' => $name($other)]));
                        }
                    }
                })
                ->disabled($locked);
        }
        $locked = $this->locked('MM_CURSEFORGE_KEY');

        return [
            Section::make(trans('minecraft-manager::strings.config.eggs'))
                ->description(trans('minecraft-manager::strings.config.eggs_help'))
                ->columns()
                ->schema($selects),
            TextInput::make('curseforge_key')
                ->label(trans('minecraft-manager::strings.config.curseforge_key'))
                ->helperText(trans('minecraft-manager::strings.config.'.($locked ? 'locked' : 'curseforge_key_help')))
                ->password()
                ->revealable()
                ->autocomplete(false)
                ->trim()
                ->regex('/^[\w$.\/-]+$/D')
                ->disabled($locked),
            Toggle::make('images')
                ->label(trans('minecraft-manager::strings.config.images'))
                ->helperText(trans('minecraft-manager::strings.config.'.($this->locked('MM_ITEM_IMAGES') ? 'locked' : 'images_help')))
                ->disabled($this->locked('MM_ITEM_IMAGES')),
        ];
    }

    public function saveSettings(array $data): void
    {
        // Locked fields are not submitted.
        $values = array_key_exists('curseforge_key', $data) ? ['MM_CURSEFORGE_KEY' => (string) $data['curseforge_key']] : [];
        if (isset($data['images'])) {
            $values['MM_ITEM_IMAGES'] = $data['images'] ? 'true' : 'false';
        }
        foreach (config('minecraft-manager.egg_variables') as $kind => $variable) {
            if (isset($data['eggs'][$kind])) {
                $values[$variable] = implode(',', $data['eggs'][$kind]);
            }
        }
        if (!$values) {
            return;
        }

        // The panel swallows exceptions from here, so a failure has to be shown by the plugin.
        $saved = rescue(function () use ($values) {
            $this->writeToEnvironment($values);

            return true;
        }, false);

        Notification::make()
            ->title(trans('minecraft-manager::strings.config.'.($saved ? 'saved' : 'failed')))
            ->status($saved ? 'success' : 'danger')
            ->send();
    }

    /** A value from the environment of the container always wins over the .env file. */
    private function locked(string $variable): bool
    {
        return ProcessEnv::has($variable) || !$this->environmentIsWritable();
    }

    /** @return array<string, string> Names of the eggs this plugin can work with, by UUID */
    private function eggs(): array
    {
        return Egg::orderBy('name')->get()->filter(fn (Egg $egg) => in_array('minecraft', $egg->tags ?? [], true))->pluck('name', 'uuid')->all();
    }
}
