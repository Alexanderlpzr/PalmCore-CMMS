<?php

use App\Domain\FruitPurchasing\Services\OilPriceService;
use App\Livewire\FruitPurchasing\TeaCalculator;
use App\Models\R100DailyUsage;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Método de la Cuerda: el archivo «CALCULO DE TASA DE PAGO CON IFS» del director.
 * Solo se escribe el peso del viaje y el % de fruta suelta; los racimos van en
 * % del peso de racimos, según la evaluación R-100 de la fruta del proveedor.
 */
function ifsCalculator(): Testable
{
    return Livewire::withQueryParams(['metodo' => 'ifs'])->test(TeaCalculator::class);
}

/**
 * Composición del ejemplo del director: 94 % maduro, 4 % sobremaduro, 1 % verde
 * masudo, 0 % verde anormal y 1 % podrido.
 */
function withDirectorComposition(Testable $component): Testable
{
    return $component
        ->set('ripePercent', '94')
        ->set('overripePercent', '4')
        ->set('unripePercent', '1')
        ->set('abnormalPercent', '0')
        ->set('rottenPercent', '1');
}

function publishIfsOilPrice(float $pricePerTon = 4_000_000): void
{
    $superAdmin = User::factory()->create(['is_super_admin' => true, 'is_active' => true]);

    app(OilPriceService::class)->publish($pricePerTon, $superAdmin);
}

it('abre con el selector de los dos métodos, ninguno activo todavía', function () {
    $this->get(route('r100.calculator'))
        ->assertOk()
        ->assertSee('¿Cómo quiere calcular?')
        ->assertSee('role="radiogroup"', false)
        ->assertSee('data-method="r100"', false)
        ->assertSee('data-method="ifs"', false)
        ->assertSee('Método R-100')
        ->assertSee('Racimo por racimo')
        ->assertSee('Método de la Cuerda')
        ->assertSee('Cálculo mediante porcentajes')
        ->assertDontSee('Índice de Fruta Suelta')
        ->assertSee('data-active-method=""', false)
        ->assertDontSee('aria-checked="true"', false)
        ->assertSee('Toque uno de los dos para empezar.')
        ->assertDontSee('¿Cuánto pesó su viaje NETO?')
        ->assertDontSee('¿Cuánto cuesta la tonelada de aceite (CPO) a precio (FEP)?');
});

it('marca el método activo y deja los dos a la vista para cambiar con un toque', function () {
    $component = Livewire::test(TeaCalculator::class)
        ->assertSet('method', '')
        ->call('chooseMethod', 'ifs')
        ->assertSet('method', 'ifs')
        ->assertSee('data-active-method="ifs"', false)
        ->assertSee('Activo')
        ->assertSee('data-method-subtitle', false)
        ->assertSee('TEA de pago con IFS (Índice de Fruta Suelta)')
        ->assertSee('data-method="r100"', false)
        ->assertSee('¿Qué porcentaje del viaje fue fruta suelta?')
        ->assertDontSee('Toque uno de los dos para empezar.')
        ->assertDontSee('Está calculando con');

    expect(substr_count($component->html(), 'aria-checked="true"'))->toBe(1)
        ->and(substr_count($component->html(), 'border-petrol-900 bg-petrol-900'))->toBe(1)
        ->and(substr_count($component->html(), 'Índice de Fruta Suelta'))->toBe(1);

    $component->call('chooseMethod', 'r100')
        ->assertSet('method', 'r100')
        ->assertSee('data-active-method="r100"', false)
        ->assertSee('¿Cuántos kilos de fruta suelta?')
        ->assertDontSee('¿Qué porcentaje del viaje fue fruta suelta?')
        ->assertDontSee('Índice de Fruta Suelta');
});

it('recuerda el método en la dirección: /r100?metodo=ifs', function () {
    $this->get(route('r100.calculator', ['metodo' => 'ifs']))
        ->assertOk()
        ->assertSee('data-active-method="ifs"', false)
        ->assertSee('¿Qué porcentaje del viaje fue fruta suelta?')
        ->assertSee('Ejemplo: 94 / 4 / 1 / 0 / 1')
        ->assertDontSee('Toque uno de los dos para empezar.');
});

it('no abre un método que no existe', function () {
    Livewire::withQueryParams(['metodo' => 'otro'])->test(TeaCalculator::class)
        ->assertSet('method', '')
        ->assertSee('Toque uno de los dos para empezar.')
        ->call('chooseMethod', 'otro')
        ->assertSet('method', '')
        ->assertDontSee('Usted recibiría');
});

it('reproduce el primer ejemplo del director: 18,9972 %', function () {
    // TF 325.130 kg, FS 6,97 %, IFS 2 %, composición 94 / 4 / 1 / 0 / 1.
    // TEA = 20,365 % + 6,97 % × 40 % × 98 % − 4,1 % = 18,99724 %.
    $component = withDirectorComposition(ifsCalculator()
        ->set('oilPricePerTon', '4.000.000')
        ->set('netWeight', '325.130')
        ->set('looseFruitPercent', '6,97')
        ->set('impurityPercent', '2'));

    $result = $component->instance()->result;

    expect($result->tea)->toEqualWithDelta(0.1899724, 0.0000001)
        ->and($component->instance()->bunchWeight)->toEqualWithDelta(302_468.439, 0.001)
        ->and($result->tripValue)->toEqualWithDelta(0.1899724 * 4_000_000 * 325.13, 1);

    $component->assertSee('19,00 %')
        ->assertSee('Usted recibiría')
        ->assertSee('✔ Todo cuadra');
});

it('reproduce el segundo ejemplo del director: 19,009 %', function () {
    // TF 37.270 kg, FS 7 %, IFS 2 %: 20,365 % + 7 % × 40 % × 98 % − 4,1 % = 19,009 %.
    $component = withDirectorComposition(ifsCalculator()
        ->set('netWeight', '37.270')
        ->set('looseFruitPercent', '7')
        ->set('impurityPercent', '2'));

    expect($component->instance()->result->tea)->toEqualWithDelta(0.19009, 0.0000001);

    $component->assertSee('19,01 %');
});

it('da lo mismo que el Método R-100 con los mismos kilos', function () {
    $ifs = withDirectorComposition(ifsCalculator()
        ->set('netWeight', '20.000')
        ->set('looseFruitPercent', '10')
        ->set('impurityPercent', '5')
        ->set('longStalkCount', '12'))->instance()->result;

    // TPR 18.000 kg: 94 % = 16.920, 4 % = 720, 1 % = 180, 1 % = 180.
    $r100 = Livewire::withQueryParams(['metodo' => 'r100'])->test(TeaCalculator::class)
        ->set('netWeight', '20.000')
        ->set('looseFruitKilos', '2.000')
        ->set('impurityPercent', '5')
        ->set('ripe', '16.920')
        ->set('overripe', '720')
        ->set('unripe', '180')
        ->set('rotten', '180')
        ->set('longStalkCount', '12')
        ->instance()->result;

    expect($ifs->tea)->toEqualWithDelta($r100->tea, 0.0000001);
});

it('arranca con los porcentajes vacíos y el ejemplo del director debajo', function () {
    ifsCalculator()
        ->assertSet('ripePercent', '')
        ->assertSet('overripePercent', '')
        ->assertSee('Ejemplo: 94 / 4 / 1 / 0 / 1 (maduro, sobremaduro, verde masudo, verde anormal, podrido)')
        ->assertSee('Deben sumar 100 %');
});

it('no da resultado mientras los porcentajes no sumen 100 %', function () {
    // Sin el 1 % de podrido suman 99 %: un tipo se quedó sin escribir.
    $component = ifsCalculator()
        ->set('netWeight', '20.000')
        ->set('ripePercent', '94')
        ->set('overripePercent', '4')
        ->set('unripePercent', '1');

    expect($component->instance()->weightsBalanced)->toBeFalse();

    $component->assertSee('Faltan 1 %')
        ->assertSee('Poner el 1 % que falta como maduro')
        ->assertSee('Primero haga que los porcentajes de los racimos sumen 100 % en el paso 3.')
        ->assertDontSee('Usted recibiría')
        ->set('rottenPercent', '3')
        ->assertSee('Sobran 2 %')
        ->assertSee('Los tipos suman más de 100 %.');
});

it('acepta porcentajes que suman 100 % salvo el redondeo', function () {
    $component = ifsCalculator()
        ->set('netWeight', '20.000')
        ->set('ripePercent', '33,33')
        ->set('overripePercent', '33,33')
        ->set('unripePercent', '33,33');

    expect($component->instance()->weightsBalanced)->toBeTrue();
});

it('pone como maduro el porcentaje que falta', function () {
    ifsCalculator()
        ->set('netWeight', '20.000')
        ->set('overripePercent', '4')
        ->set('unripePercent', '1')
        ->set('rottenPercent', '1')
        ->call('fillRipeWithRemainder')
        ->assertSet('ripePercent', '94')
        ->assertSee('✔ Todo cuadra');
});

it('muestra los kilos de fruta suelta y de racimos que salen del porcentaje', function () {
    ifsCalculator()
        ->set('netWeight', '37.270')
        ->set('looseFruitPercent', '7')
        ->assertSee('2.609 kg')
        ->assertSee('34.661 kg');
});

it('conserva el precio y el peso del viaje al cambiar de método', function () {
    publishIfsOilPrice();

    Livewire::withQueryParams(['metodo' => 'r100'])->test(TeaCalculator::class)
        ->set('netWeight', '20.000')
        ->set('impurityPercent', '5')
        ->call('chooseMethod', 'ifs')
        ->assertSet('oilPricePerTon', '4.000.000')
        ->assertSet('netWeight', '20.000')
        ->assertSet('impurityPercent', '5');
});

it('dice en el mensaje de WhatsApp que se calculó con IFS', function () {
    publishIfsOilPrice();

    $url = withDirectorComposition(ifsCalculator()
        ->set('netWeight', '37.270')
        ->set('looseFruitPercent', '7')
        ->set('impurityPercent', '2'))->instance()->whatsappUrl;

    expect(rawurldecode($url))
        ->toContain('*Palmo* · Método de la Cuerda de la Extractora El Pajuil')
        ->toContain('Rendimiento (TEA): 19,01 %')
        ->not->toContain('Método R-100');
});

it('otro viaje con IFS borra el viaje pero deja el % de los racimos', function () {
    publishIfsOilPrice();

    withDirectorComposition(ifsCalculator()
        ->set('netWeight', '37.270')
        ->set('looseFruitPercent', '7')
        ->set('impurityPercent', '2'))
        ->call('startOver')
        ->assertSet('netWeight', '')
        ->assertSet('looseFruitPercent', '')
        ->assertSet('impurityPercent', '')
        ->assertSet('ripePercent', '94')
        ->assertSet('rottenPercent', '1')
        ->assertSet('oilPricePerTon', '4.000.000')
        ->assertSet('method', 'ifs');
});

it('muestra con su porcentaje lo que pierde por no hacer paloterapia', function () {
    withDirectorComposition(ifsCalculator()
        ->set('oilPricePerTon', '4.000.000')
        ->set('netWeight', '37.270')
        ->set('looseFruitPercent', '7'))
        ->assertSee('Sobremaduros (4 %): $ ')
        ->assertSee('Podridos (1 %): $ ');
});

it('no calcula con porcentajes fuera de rango', function () {
    ifsCalculator()
        ->set('netWeight', '20.000')
        ->set('ripePercent', '100')
        ->set('looseFruitPercent', '100')
        ->assertSee('La fruta suelta tiene que ser menos del 100 % del viaje.')
        ->assertDontSee('Usted recibiría')
        ->set('looseFruitPercent', '-1')
        ->assertSee('El porcentaje de fruta suelta no puede ser negativo.')
        ->set('looseFruitPercent', '')
        ->set('overripePercent', '-2')
        ->assertSee('Los porcentajes no pueden ser negativos.');
});

it('cuenta el viaje calculado con IFS una sola vez', function () {
    $component = withDirectorComposition(ifsCalculator()->set('netWeight', '37.270'));

    expect(R100DailyUsage::query()->sum('calculations'))->toEqual(1);

    $component->set('looseFruitPercent', '7');

    expect(R100DailyUsage::query()->sum('calculations'))->toEqual(1);
});
