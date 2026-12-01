<?php

namespace App\Filament\Pages;

use App\Domain\Commercial\Support\CommercialSettings;
use App\Domain\Commercial\Support\CommercialSettingsStore;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Los topes del módulo comercial que antes estaban fijos en el código: el semáforo
 * nacional, la acidez, el plazo de pago y los avisos. Los cambia la Directora
 * Administrativa (2026-12-01).
 */
class AjustesComerciales extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Comercial';

    protected static ?string $navigationLabel = 'Ajustes comerciales';

    protected static ?string $title = 'Ajustes comerciales';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'ajustes-comerciales';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('create', Customer::class) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(CommercialSettings::for($this->tenant()->id)->toArray());
    }

    public function getSubheading(): ?string
    {
        $by = data_get($this->tenant()->settings, 'commercial.updated_by');
        $at = data_get($this->tenant()->settings, 'commercial.updated_at');

        return $by && $at
            ? "Último cambio: {$by}, el ".CarbonImmutable::parse($at)->setTimezone($this->tenant()->plantTimezone())->format('d/m/Y H:i').'.'
            : 'Están los valores con los que nació el módulo.';
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        $number = fn (string $name, string $label, string $suffix): TextInput => TextInput::make($name)->label($label)->numeric()->suffix($suffix)->required();

        return $schema->components([
            Section::make('Semáforo de la parte nacional')
                ->description('Se usa en el Cuadro cruce, el tablero de Dirección y el informe de gerencia.')
                ->columns(2)
                ->schema([
                    $number('nationalRedAtMost', 'Rojo con esto o menos', '%')->minValue(0)->maxValue(99),
                    $number('nationalGreenFrom', 'Verde desde', '%')->minValue(1)->maxValue(100)->gt('nationalRedAtMost')
                        ->validationMessages(['gt' => 'El verde debe empezar por encima del rojo.']),
                ]),
            Section::make('Calidad y tanques')
                ->columns(2)
                ->schema([
                    $number('acidityLimit', 'Acidez máxima', '%')->minValue(0.1)->maxValue(100)
                        ->helperText('Por encima se marca en rojo y se avisa.'),
                    $number('staleTankAfterDays', 'Avisar si los tanques llevan sin medir más de', 'días')->integer()->minValue(1)->maxValue(60),
                ]),
            Section::make('Facturas y cartera')
                ->columns(2)
                ->schema([
                    $number('paymentTermsDays', 'Plazo de pago de un cliente nuevo', 'días')->integer()->minValue(0)->maxValue(365)
                        ->helperText('Cada cliente tiene el suyo, en «Clientes»: este es con el que nace uno nuevo.'),
                    $number('uninvoicedAfterDays', 'Avisar si un cargue recibido sigue sin facturar después de', 'días')->integer()->minValue(1)->maxValue(60),
                ]),
            Section::make('Ofertas mercantiles')
                ->columns(2)
                ->schema([
                    $number('lastTruckTons', 'Avisar que queda un cargue cuando el saldo llega a', 'tn')->minValue(1)->maxValue(1000),
                    $number('closingToleranceTons', 'Dar la oferta por cumplida con un saldo de', 'tn')->minValue(0)->maxValue(100),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('guardar')
                ->footer([
                    Actions::make([
                        Action::make('guardar')->label('Guardar')->submit('guardar'),
                        Action::make('fabrica')
                            ->label('Volver a los valores iniciales')
                            ->color('gray')
                            ->action(fn () => $this->form->fill((new CommercialSettings)->toArray())),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function guardar(): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var User $user */
        $user = auth()->user();

        try {
            app(CommercialSettingsStore::class)->save($this->tenant(), CommercialSettings::fromArray($this->form->getState()), $user);
        } catch (\DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title('Ajustes guardados')->success()->send();
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return Filament::getTenant();
    }
}
