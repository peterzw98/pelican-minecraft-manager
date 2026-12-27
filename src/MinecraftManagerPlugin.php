<?php

namespace MinecraftManager;

use App\Contracts\Plugins\HasPluginSettings;
use App\Helpers\ProcessEnv;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Panel;
use MinecraftManager\Filament\Server\Pages\{GameSettings, Modpacks, Mods, Players, Plugins, Software};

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
            $panel->pages([Plugins::class, Mods::class, Modpacks::class, Software::class, GameSettings::class, Players::class]);
        }
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return ['curseforge_key' => config('minecraft-manager.curseforge.key')];
    }

    public function getSettingsForm(): array
    {
        // A value from the environment of the container always wins over the .env file.
        $locked = ProcessEnv::has('MM_CURSEFORGE_KEY') || !$this->environmentIsWritable();

        return [
            TextInput::make('curseforge_key')
                ->label(trans('minecraft-manager::strings.config.curseforge_key'))
                ->helperText(trans('minecraft-manager::strings.config.'.($locked ? 'locked' : 'curseforge_key_help')))
                ->password()
                ->revealable()
                ->autocomplete(false)
                ->trim()
                ->regex('/^[\w$.\/-]+$/D')
                ->disabled($locked),
        ];
    }

    public function saveSettings(array $data): void
    {
        // A locked field is not submitted.
        if (!array_key_exists('curseforge_key', $data)) {
            return;
        }

        // The panel swallows exceptions from here, so a failure has to be shown by the plugin.
        $saved = rescue(function () use ($data) {
            $this->writeToEnvironment(['MM_CURSEFORGE_KEY' => (string) $data['curseforge_key']]);

            return true;
        }, false);

        Notification::make()
            ->title(trans('minecraft-manager::strings.config.'.($saved ? 'saved' : 'failed')))
            ->status($saved ? 'success' : 'danger')
            ->send();
    }
}
