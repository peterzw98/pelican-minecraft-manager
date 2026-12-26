<?php

namespace MinecraftManager\Filament\Server\Pages;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use MinecraftManager\Operations;
use Throwable;

class Modpacks extends Minecraft
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-box';
    protected static ?string $slug = 'modpacks';
    protected static ?string $navigationLabel = 'Modpacks';
    protected static ?string $title = 'Modpacks';
    protected static ?int $navigationSort = 30;
    protected string $view = 'minecraft-manager::modpacks';

    public string $project = '';

    public function checkPack(): void
    {
        $server = $this->server();
        $this->proposal = null;
        abort_unless(Operations::permitted($server, auth()->user()), 403);
        if (!RateLimiter::attempt('mm:pack:'.$server->uuid, 5, fn () => true)) {
            $this->addError('plan', 'Bitte warte einen Moment.');
            return;
        }
        try {
            $installed = Operations::installedPack($server->uuid);
            $this->proposal = Operations::packPreview($server, auth()->user(), $installed['id'] ?? trim($this->project));
        } catch (DomainException $e) {
            $this->addError('plan', $e->getMessage());
        } catch (Throwable) {
            $this->addError('plan', 'Das Modrinth-Pack konnte nicht gelesen werden.');
        }
    }

    public function checkRemoval(): void
    {
        $server = $this->server();
        $this->proposal = null;
        abort_unless(Operations::permitted($server, auth()->user()), 403);
        try {
            $this->proposal = Operations::removePackPreview($server, auth()->user());
        } catch (DomainException $e) {
            $this->addError('plan', $e->getMessage());
        }
    }

    protected function getViewData(): array
    {
        $server = $this->server();
        $lab = Operations::permitted($server, auth()->user());
        $pack = Operations::installedPack($server->uuid);
        $last = $lab ? DB::table('mm_operations')->where('server', $server->uuid)->latest('id')->first() : null;

        return compact('lab', 'pack', 'last', 'server');
    }
}
