<?php

namespace App\Support;

use App\Filament\Pages\Inicio;
use App\Filament\Platform\Pages\PlatformDashboard;
use App\Models\Employee;
use Filament\Facades\Filament;
use Filament\Pages\BasePage;
use Filament\Pages\Page;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * El botón «Volver», uno solo para toda la plataforma: arriba a la izquierda de cada
 * pantalla, sin que cada una tenga que acordarse de ponerlo.
 *
 * Aquí se decide lo que el servidor sabe: cómo se llama la pantalla, cuál es la de arriba
 * (la ficha vuelve a su listado; el listado, a la portada del usuario) y cuál es la
 * portada, que no lleva botón. De dónde venía la persona lo sabe el navegador: lo lleva la
 * vista filament.boton-volver, y esto es el respaldo cuando llegó por un enlace directo.
 */
class BackNavigation
{
    /**
     * @return array{usuario: string, titulo: string, destino: string, destinoTitulo: string, portada: bool, formulario: bool}|null
     */
    public static function for(BasePage $page): ?array
    {
        if (! $page instanceof Page || auth()->guest()) {
            return null;
        }

        $home = self::homePage();
        [$url, $label] = self::parent($page) ?? [$home::getUrl(), self::menuLabel($home)];

        return [
            'usuario' => substr(hash('sha256', (string) auth()->id()), 0, 12),
            'titulo' => self::title($page),
            'destino' => $url,
            'destinoTitulo' => $label,
            'portada' => $page::class === $home || in_array($page::class, [Inicio::class, PlatformDashboard::class], true),
            'formulario' => self::isPassingForm($page),
        ];
    }

    /** @return class-string<Page> */
    private static function homePage(): string
    {
        return Filament::getCurrentPanel()?->getId() === 'platform'
            ? PlatformDashboard::class
            : Inicio::landingPage() ?? Inicio::class;
    }

    /**
     * El listado del recurso, si la pantalla es una ficha o un formulario y el usuario
     * puede abrirlo.
     *
     * @return array{string, string}|null
     */
    private static function parent(Page $page): ?array
    {
        if (! $page instanceof ResourcePage) {
            return null;
        }

        $resource = $page::getResource();
        $index = $resource::getPages()['index'] ?? null;

        if ($index === null || $index->getPage() === $page::class || ! $resource::canAccess()) {
            return null;
        }

        return [$resource::getUrl('index'), $resource::getNavigationLabel()];
    }

    /**
     * El nombre con el que la pantalla sale en el menú.
     *
     * @param  class-string<Page>  $page
     */
    private static function menuLabel(string $page): string
    {
        return is_subclass_of($page, ResourcePage::class)
            ? $page::getResource()::getNavigationLabel()
            : $page::getNavigationLabel();
    }

    /**
     * Un formulario por el que se pasa y al que no se vuelve: crear, y editar cuando el
     * registro tiene además su ficha. Donde no la hay, la de editar es la ficha.
     */
    private static function isPassingForm(Page $page): bool
    {
        return $page instanceof CreateRecord
            || ($page instanceof EditRecord && $page::getResource()::hasPage('view'));
    }

    /**
     * Como la reconoce quien la acaba de ver: la ficha por su registro («Prensa 1», y no
     * «Ver equipo»), lo demás por su título.
     */
    private static function title(Page $page): string
    {
        $title = $page instanceof ViewRecord || $page instanceof EditRecord
            ? self::recordTitle($page)
            : $page->getTitle();

        return $title instanceof Htmlable
            ? trim(html_entity_decode(strip_tags($title->toHtml())))
            : $title;
    }

    /**
     * El trabajador por su nombre (su título en el panel es la cédula), y los recursos que
     * no declaran qué campo es su título, por el que lo sea.
     */
    private static function recordTitle(ViewRecord|EditRecord $page): string|Htmlable
    {
        $record = $page->getRecord();

        if ($record instanceof Employee) {
            return $record->fullName();
        }

        $resource = $page::getResource();
        $title = $resource::getRecordTitle($record);

        if (filled($title) && $title !== $resource::getModelLabel()) {
            return $title;
        }

        $attributes = $record->getAttributes();

        foreach (['work_order_number', 'request_number', 'name', 'title'] as $attribute) {
            if (filled($attributes[$attribute] ?? null)) {
                return (string) $attributes[$attribute];
            }
        }

        return $resource::getTitleCaseModelLabel();
    }
}
