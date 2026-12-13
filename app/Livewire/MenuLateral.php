<?php

namespace App\Livewire;

use App\Support\MainMenu;
use Filament\Livewire\Sidebar;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Renderless;

/**
 * La barra lateral del panel de la planta, en lugar de la de Filament: secciones, favoritos,
 * buscador y números. Abrir, plegar y buscar es del navegador; al servidor solo llega la
 * estrella, sin volver a pintar el menú.
 */
class MenuLateral extends Sidebar
{
    #[Exposed]
    #[Renderless]
    public function alternarFavorito(string $pantalla): void
    {
        MainMenu::toggleFavorite($pantalla);
    }

    #[Unexposed]
    public function render(): View
    {
        return view('filament.menu.lateral', ['menu' => MainMenu::build()]);
    }
}
