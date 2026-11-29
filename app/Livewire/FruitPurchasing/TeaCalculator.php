<?php

namespace App\Livewire\FruitPurchasing;

use App\Domain\FruitPurchasing\Services\OilPriceService;
use App\Domain\FruitPurchasing\Services\R100UsageCounter;
use App\Domain\FruitPurchasing\Support\ColombianNumber;
use App\Domain\FruitPurchasing\Support\R100Calculator;
use App\Domain\FruitPurchasing\Support\R100Result;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Calculadora pública R-100: cualquier proveedor digita lo que le dieron en
 * báscula y tolva y ve la TEA a pagar, lo que recibiría y cómo ganar más.
 *
 * Tiene dos métodos, que el proveedor elige al entrar y puede cambiar:
 *
 * - Método R-100: la báscula da el peso neto del viaje y el de la fruta
 *   suelta; el peso de racimos (TPR) es la diferencia, y el proveedor reparte
 *   esos kilos entre los cinco tipos de racimo.
 * - Método de la Cuerda (archivo del director): solo el peso del viaje y el % de
 *   fruta suelta; los racimos van en % del TPR, según la última evaluación
 *   R-100 de su fruta. Los kilos salen de esos porcentajes y la fórmula es la
 *   misma, así que da lo mismo que el R-100 con esos kilos.
 *
 * En los dos, la tolva da el % de impureza de la fruta suelta; su calidad
 * (CFS) es 100 % menos esa impureza. El precio de la tonelada de aceite lo
 * escribe el proveedor; arranca con el que publica un super admin en
 * /r100/admin, si hay uno. No guarda nada.
 */
class TeaCalculator extends Component
{
    /** Los cinco tipos de racimo, en el orden en que se muestran. */
    public const BUNCH_FIELDS = ['ripe', 'overripe', 'unripe', 'abnormal', 'rotten'];

    public const METHOD_R100 = 'r100';

    public const METHOD_IFS = 'ifs';

    /** Con IFS, cuánto se pueden alejar de 100 % los porcentajes por redondeo. */
    public const PERCENT_TOLERANCE = 0.05;

    /** Nombre de cada método, como se le muestra al proveedor. */
    public const METHOD_NAMES = [
        self::METHOD_R100 => 'Método R-100',
        self::METHOD_IFS => 'Método de la Cuerda',
    ];

    /** Lo que va debajo de «TEA de pago» mientras se calcula con ese método. */
    public const METHOD_SUBTITLES = [
        self::METHOD_IFS => 'TEA de pago con IFS (Índice de Fruta Suelta)',
    ];

    /** Vacío mientras el proveedor no elija; la dirección lo recuerda: /r100?metodo=ifs. */
    #[Url(as: 'metodo', history: true, except: '')]
    public string $method = '';

    public string $oilPricePerTon = '';

    public string $netWeight = '';

    public string $looseFruitKilos = '';

    public string $impurityPercent = '';

    public string $ripe = '';

    public string $overripe = '';

    public string $unripe = '';

    public string $abnormal = '';

    public string $rotten = '';

    public string $longStalkCount = '';

    /** Método de la Cuerda: % del viaje que llegó como fruta suelta (FS). */
    public string $looseFruitPercent = '';

    /** Método de la Cuerda: % del peso de racimos (TPR) de cada tipo. */
    public string $ripePercent = '';

    public string $overripePercent = '';

    public string $unripePercent = '';

    public string $abnormalPercent = '';

    public string $rottenPercent = '';

    /** Este viaje ya se contó como cálculo; se vuelve a contar tras «Calcular otro viaje». */
    #[Locked]
    public bool $calculationCounted = false;

    public function mount(): void
    {
        if (! array_key_exists($this->method, self::METHOD_NAMES)) {
            $this->method = '';
        }

        $published = $this->oilPrice;
        $this->oilPricePerTon = $published !== null ? ColombianNumber::format($published['price']) : '';

        // mount solo corre al abrir la página, no en cada número que se escribe.
        app(R100UsageCounter::class)->recordVisit(request()->userAgent());
    }

    /**
     * Abre la calculadora del método elegido. El precio y lo que ya escribió del
     * viaje (peso, impureza, tallos) se conservan al cambiar de método.
     */
    public function chooseMethod(string $method): void
    {
        if (! array_key_exists($method, self::METHOD_NAMES) || $method === $this->method) {
            return;
        }

        $this->method = $method;
        $this->calculationCounted = false;
        $this->countCalculationOnce();
    }

    /**
     * El método elegido, o null mientras no haya uno (o venga uno que no existe).
     */
    #[Computed]
    public function activeMethod(): ?string
    {
        return array_key_exists($this->method, self::METHOD_NAMES) ? $this->method : null;
    }

    /**
     * Cuenta un cálculo la primera vez que el viaje da un resultado completo
     * (los racimos cuadran). Seguir cambiando números no vuelve a contar.
     */
    public function updated(): void
    {
        $this->countCalculationOnce();
    }

    private function countCalculationOnce(): void
    {
        if ($this->calculationCounted) {
            return;
        }

        // Lo que se calculó antes del cambio no sirve: se vuelve a calcular.
        unset($this->activeMethod, $this->problems, $this->result, $this->weightsBalanced, $this->bunchWeight, $this->looseFruitShare,
            $this->distributedPercent, $this->remainingPercent, $this->percentagesAddUp);

        if ($this->result !== null && $this->weightsBalanced) {
            app(R100UsageCounter::class)->recordCalculation();
            $this->calculationCounted = true;
        }
    }

    /**
     * ¿El precio de la casilla es el que publicó la extractora? Para decirlo en
     * la página y en el mensaje de WhatsApp solo cuando es cierto.
     */
    #[Computed]
    public function usesPublishedPrice(): bool
    {
        return $this->oilPrice !== null
            && $this->oilPrice['updatedAt'] !== null
            && $this->number($this->oilPricePerTon) === $this->oilPrice['price'];
    }

    /**
     * Un precio por tonelada tan bajo casi seguro es el del kilo. Se avisa, pero
     * no se bloquea: el proveedor decide.
     */
    #[Computed]
    public function oilPriceLooksPerKilo(): bool
    {
        $price = $this->number($this->oilPricePerTon);

        return $price !== null && $price > 0 && $price < OilPriceService::MINIMUM_PRICE;
    }

    /**
     * El precio publicado de la tonelada de aceite, o null si todavía no hay.
     *
     * @return array{price: float, updatedAt: Carbon|null, updatedBy: string|null}|null
     */
    #[Computed]
    public function oilPrice(): ?array
    {
        return app(OilPriceService::class)->current();
    }

    /**
     * Lo que falta por repartir se cuenta como racimo maduro, que es lo que trae
     * la mayoría del viaje: los kilos en el R-100, el % con IFS.
     */
    public function fillRipeWithRemainder(): void
    {
        if ($this->activeMethod === self::METHOD_IFS) {
            $this->ripePercent = ColombianNumber::format(round(max(0.0, 100 - $this->otherBunchesTotal('Percent')), 2));
        } elseif ($this->bunchWeight !== null && $this->bunchWeight > 0) {
            $this->ripe = ColombianNumber::format(max(0.0, $this->bunchWeight - $this->otherBunchesTotal()));
        } else {
            return;
        }

        $this->countCalculationOnce();
    }

    /**
     * Borra el viaje y deja el precio y el método. Con IFS deja también el % de
     * cada tipo de racimo: sale de la evaluación R-100 de su fruta, no del viaje.
     */
    public function startOver(): void
    {
        $this->reset(['netWeight', 'looseFruitKilos', 'impurityPercent', ...self::BUNCH_FIELDS, 'longStalkCount', 'looseFruitPercent', 'calculationCounted']);
    }

    /**
     * Valores de la ecuación por tipo de racimo, para mostrarlos junto a cada campo.
     *
     * @return array{ripe: float, overripe: float, unripe: float, abnormal: float, rotten: float}
     */
    #[Computed]
    public function bunchValues(): array
    {
        return config('palmcore.r100.bunch_values');
    }

    /**
     * Peso de racimos (TPR) = peso neto del viaje − fruta suelta. Null mientras
     * falte el neto o la fruta suelta pese tanto como el viaje.
     */
    #[Computed]
    public function bunchWeight(): ?float
    {
        $netWeight = $this->number($this->netWeight);

        if ($netWeight === null || $netWeight <= 0) {
            return null;
        }

        $bunchWeight = $netWeight - max(0.0, $this->tripKilos()['looseFruit']);

        return $bunchWeight > 0 ? $bunchWeight : null;
    }

    /**
     * Parte del viaje que llegó como fruta suelta (0,10 = 10 %).
     */
    #[Computed]
    public function looseFruitShare(): ?float
    {
        $netWeight = $this->number($this->netWeight);

        return $netWeight !== null && $netWeight > 0
            ? max(0.0, $this->tripKilos()['looseFruit']) / $netWeight
            : null;
    }

    /**
     * Kilos de fruta suelta del viaje (TFS). Con IFS salen del %: TF × FS.
     */
    #[Computed]
    public function looseFruitWeight(): float
    {
        return max(0.0, $this->tripKilos()['looseFruit']);
    }

    /**
     * Qué pasos ya están listos, para pintarlos en verde con ✔. El 2 (fruta
     * suelta) es opcional: queda listo apenas el 1 lo está y sus campos no tienen
     * errores. El 3 queda listo cuando los tipos de racimo cuadran con el TPR.
     *
     * @return array{1: bool, 2: bool, 3: bool}
     */
    #[Computed]
    public function completedSteps(): array
    {
        $netWeight = $this->number($this->netWeight);
        $netWeightReady = $netWeight !== null && $netWeight > 0;

        $impurity = $this->number($this->impurityPercent) ?? 0.0;
        $looseFruitReady = $netWeightReady
            && $this->looseFruitProblem() === null
            && $impurity >= 0 && $impurity <= 100;

        return [
            1 => $netWeightReady,
            2 => $looseFruitReady,
            3 => $looseFruitReady && $this->weightsBalanced,
        ];
    }

    #[Computed]
    public function distributedKilos(): float
    {
        $kilos = $this->tripKilos();

        return collect(self::BUNCH_FIELDS)->sum(fn (string $field): float => max(0.0, $kilos[$field]));
    }

    /**
     * Método de la Cuerda: cuánto suman los porcentajes de los tipos de racimo.
     */
    #[Computed]
    public function distributedPercent(): float
    {
        return $this->otherBunchesTotal('Percent') + max(0.0, $this->number($this->ripePercent) ?? 0.0);
    }

    /**
     * Método de la Cuerda: lo que les falta a los porcentajes para llegar a 100 %
     * (negativo si se pasan).
     */
    #[Computed]
    public function remainingPercent(): float
    {
        return 100 - $this->distributedPercent;
    }

    /**
     * Kilos de racimo que faltan por repartir entre los tipos (negativo si sobran).
     */
    #[Computed]
    public function remainingKilos(): ?float
    {
        return $this->bunchWeight !== null ? $this->bunchWeight - $this->distributedKilos : null;
    }

    /**
     * Lo que impide calcular, dicho como se lo diría una persona.
     *
     * @return list<string>
     */
    #[Computed]
    public function problems(): array
    {
        if ($this->activeMethod === null) {
            return ['Elija arriba cómo quiere calcular.'];
        }

        $problems = [];

        $netWeight = $this->number($this->netWeight);
        if ($netWeight === null || $netWeight <= 0) {
            $problems[] = 'Escriba cuánto pesó su viaje neto.';
        }

        if (($looseFruitProblem = $this->looseFruitProblem()) !== null) {
            $problems[] = $looseFruitProblem;
        }

        $impurity = $this->number($this->impurityPercent) ?? 0.0;
        if ($impurity < 0 || $impurity > 100) {
            $problems[] = 'El porcentaje de impureza debe estar entre 0 y 100.';
        }

        $usesIfs = $this->activeMethod === self::METHOD_IFS;
        foreach (self::BUNCH_FIELDS as $field) {
            if (($this->number($this->{$usesIfs ? $field.'Percent' : $field}) ?? 0.0) < 0) {
                $problems[] = $usesIfs ? 'Los porcentajes no pueden ser negativos.' : 'Los kilos no pueden ser negativos.';
                break;
            }
        }

        $longStalks = $this->number($this->longStalkCount) ?? 0.0;
        if ($longStalks < 0 || floor($longStalks) !== $longStalks) {
            $problems[] = 'Los racimos con tallo largo se cuentan enteros: 0, 1, 2…';
        }

        if (($this->number($this->oilPricePerTon) ?? 0.0) < 0) {
            $problems[] = 'El precio no puede ser negativo.';
        }

        return $problems;
    }

    #[Computed]
    public function result(): ?R100Result
    {
        if ($this->problems !== []) {
            return null;
        }

        return R100Calculator::fromConfig()->calculate(...$this->calculatorArguments());
    }

    /**
     * @return array{level: string, label: string, message: string}|null
     */
    #[Computed]
    public function quality(): ?array
    {
        if ($this->result === null || ! $this->weightsBalanced) {
            return null;
        }

        $levels = config('palmcore.r100.quality_levels');
        $fruitTea = $this->result->tea + $this->result->industrialFactor;

        return match (true) {
            $fruitTea >= $levels['excellent'] => ['level' => 'excellent', 'label' => 'Excelente', 'message' => 'Su fruta llegó en muy buen estado. ¡Siga así!'],
            $fruitTea >= $levels['good'] => ['level' => 'good', 'label' => 'Buena', 'message' => 'Va bien. Con unos ajustes puede ganar más.'],
            default => ['level' => 'improve', 'label' => 'Puede mejorar', 'message' => 'Hay plata quedándose en el camino. Mire los consejos.'],
        };
    }

    #[Computed]
    public function weightsBalanced(): bool
    {
        if ($this->result === null) {
            return false;
        }

        return $this->activeMethod === self::METHOD_IFS
            ? $this->percentagesAddUp
            : $this->result->weightsAreBalanced($this->bunchWeight);
    }

    /**
     * Método de la Cuerda: los porcentajes suman 100 %. Se pide exacto (salvo
     * redondeo, como 33,33 × 3): un 99 % es un tipo que se quedó sin escribir.
     */
    #[Computed]
    public function percentagesAddUp(): bool
    {
        return abs($this->remainingPercent) <= self::PERCENT_TOLERANCE;
    }

    /**
     * Consejos para el próximo viaje. Cuando se puede, cuánto ganaría con cada uno:
     * se recalcula el viaje con el cambio y se compara.
     *
     * @return list<array{key: string, title: string, text: string, teaGain: float|null, moneyGain: float|null, gainLabel: string, details: list<string>, isLoss: bool}>
     */
    #[Computed]
    public function tips(): array
    {
        if ($this->result === null || ! $this->weightsBalanced) {
            return [];
        }

        $tips = [];
        $kilos = $this->tripKilos();
        $unripe = $kilos['unripe'];
        $overripeAndRotten = $kilos['overripe'] + $kilos['rotten'];
        $looseFruitPercent = $this->looseFruitShare * 100;
        $impurity = $this->number($this->impurityPercent) ?? 0.0;
        $longStalks = $this->number($this->longStalkCount) ?? 0.0;

        if ($unripe > 0) {
            $tips[] = $this->tip('water', 'Aguaterapia a los racimos verdes masudos (RVM)', 'Solo para los verdes masudos (RVM), los que tienen color de maduro pero no han soltado ningún fruto. Moje con agua esos racimos unos minutos y déjelos uno o dos días hasta que suelten fruto. Llegan como maduros y valen más.',
                ['ripe' => $kilos['ripe'] + $unripe, 'unripe' => 0.0]);
        }

        if ($overripeAndRotten > 0) {
            $tips[] = $this->threshingTip();
        }

        if ($longStalks > 0) {
            $tips[] = $this->tip('stalk', 'Corte el tallo al ras', 'Los racimos con pedúnculo largo le descuentan. Córtelos cerca del racimo antes de cargar.',
                ['longStalkCount' => 0]);
        }

        if ($looseFruitPercent > 0 && $impurity > 0) {
            $tips[] = $this->tip('clean', 'Envíe la fruta suelta limpia', 'Sin hojas, palos ni tierra. La impureza le resta valor a cada kilo de fruta suelta.',
                ['looseFruitQuality' => 1.0]);
        }

        if ($looseFruitPercent < 98) {
            $tips[] = $this->tip('pick', 'Recoja la fruta suelta del suelo', 'Cada fruto cuenta: por cada 1 % más de fruta suelta en el viaje, su TEA sube 0,4 puntos. Recójala antes de 3 días.',
                ['looseFruitShare' => ($looseFruitPercent + 1) / 100], 'Por cada 1 % más');
        }

        return $tips;
    }

    #[Computed]
    public function whatsappUrl(): ?string
    {
        if ($this->result === null || ! $this->weightsBalanced) {
            return null;
        }

        $lines = [
            '*Palmo* · '.self::METHOD_NAMES[$this->activeMethod].' de la Extractora El Pajuil',
            'Peso neto del viaje: '.number_format($this->number($this->netWeight), 0, ',', '.').' kg',
            'Rendimiento (TEA): '.number_format($this->result->tea * 100, 2, ',', '.').' %'.($this->quality ? ' — '.$this->quality['label'] : ''),
        ];

        if ($this->result->tripValue !== null) {
            $priceLine = 'Precio del aceite usado: $ '.number_format($this->number($this->oilPricePerTon), 0, ',', '.').' la tonelada';
            if ($this->usesPublishedPrice) {
                $priceLine .= ' (publicado por la extractora el '.$this->oilPrice['updatedAt']->timezone(config('app.timezone'))->format('d/m/Y').')';
            }

            $lines[] = $priceLine;
            $lines[] = 'Valor estimado del viaje: $ '.number_format($this->result->tripValue, 0, ',', '.');
        }

        $lines[] = 'Calcule el suyo: '.route('r100.calculator');

        return 'https://wa.me/?text='.rawurlencode(implode("\n", $lines));
    }

    public function render(): View
    {
        return view('livewire.fruit-purchasing.tea-calculator');
    }

    /**
     * @param  array<string, float|int>|null  $changes  argumentos de la calculadora que cambian si se sigue el consejo
     * @return array{key: string, title: string, text: string, teaGain: float|null, moneyGain: float|null, gainLabel: string, details: list<string>, isLoss: bool}
     */
    private function tip(string $key, string $title, string $text, ?array $changes, string $gainLabel = 'Podría ganar'): array
    {
        $teaGain = null;
        $moneyGain = null;

        if ($changes !== null) {
            $improved = R100Calculator::fromConfig()->calculate(...array_merge($this->calculatorArguments(), $changes));
            $teaGain = $improved->tea - $this->result->tea;
            $moneyGain = $improved->tripValue !== null ? $improved->tripValue - $this->result->tripValue : null;
        }

        $details = [];
        $isLoss = false;

        return compact('key', 'title', 'text', 'teaGain', 'moneyGain', 'gainLabel', 'details', 'isLoss');
    }

    /**
     * Paloterapia: lo que pierde por mandar enteros los sobremaduros y podridos,
     * con la fórmula del ingeniero. Por cada kilo de racimo se recupera
     * fruta × recuperación de fruta suelta (50 % × 70 %), que paga 40 %, en vez
     * de lo que paga el racimo (12,5 % el sobremaduro, 1,5 % el podrido):
     *
     *   pérdida = kilos × precio del kilo de aceite × (50 %·70 %·40 % − valor del racimo)
     *
     * Sin precio, la misma pérdida se muestra en puntos de TEA del viaje.
     *
     * @return array{key: string, title: string, text: string, teaGain: float|null, moneyGain: float|null, gainLabel: string, details: list<string>, isLoss: bool}
     */
    private function threshingTip(): array
    {
        $recoveredValue = config('palmcore.r100.threshing.fruit_share')
            * config('palmcore.r100.threshing.recovered_share')
            * config('palmcore.r100.loose_fruit_value');

        $oilPricePerKilo = ($this->number($this->oilPricePerTon) ?? 0.0) > 0
            ? $this->number($this->oilPricePerTon) / 1000
            : null;

        $lostOilKilos = 0.0;
        $details = [];
        $tripKilos = $this->tripKilos();
        $usesIfs = $this->activeMethod === self::METHOD_IFS;

        foreach (['overripe' => 'Sobremaduros', 'rotten' => 'Podridos'] as $field => $label) {
            $kilos = $tripKilos[$field];
            $perKilo = $recoveredValue - $this->bunchValues[$field];

            if ($kilos <= 0 || $perKilo <= 0) {
                continue;
            }

            $lostOilKilos += $kilos * $perKilo;

            if ($oilPricePerKilo !== null) {
                // Con IFS se muestra el % que escribió: los kilos saldrían con decimales.
                $amount = $usesIfs
                    ? ColombianNumber::format($this->number($this->{$field.'Percent'})).' %'
                    : ColombianNumber::format($kilos).' kg';
                $details[] = $label.' ('.$amount.'): $ '.number_format($kilos * $perKilo * $oilPricePerKilo, 0, ',', '.');
            }
        }

        return [
            'key' => 'stick',
            'title' => 'Paloterapia a los sobremaduros (RSM) y podridos (RP)',
            'text' => 'Meta el racimo en un saco y golpéelo para que suelte el fruto. Deje el raquis vacío en el campo y envíe solo el fruto suelto: así no pierde puntos.',
            'teaGain' => $lostOilKilos / ($this->number($this->netWeight) ?: 1.0),
            'moneyGain' => $oilPricePerKilo !== null ? $lostOilKilos * $oilPricePerKilo : null,
            'gainLabel' => 'Está perdiendo',
            'details' => $details,
            'isLoss' => true,
        ];
    }

    /**
     * @return array{bunchWeight: float, ripe: float, overripe: float, unripe: float, abnormal: float, rotten: float, looseFruitShare: float, looseFruitQuality: float, industrialFactor: float, longStalkCount: int, oilPricePerTon: float|null}
     */
    private function calculatorArguments(): array
    {
        $kilos = $this->tripKilos();

        return [
            'bunchWeight' => $this->bunchWeight,
            'ripe' => $kilos['ripe'],
            'overripe' => $kilos['overripe'],
            'unripe' => $kilos['unripe'],
            'abnormal' => $kilos['abnormal'],
            'rotten' => $kilos['rotten'],
            'looseFruitShare' => $this->looseFruitShare,
            'looseFruitQuality' => (100 - ($this->number($this->impurityPercent) ?? 0.0)) / 100,
            // El FACIND es de la planta: sale solo de la configuración, el proveedor no lo ve ni lo cambia.
            'industrialFactor' => (float) config('palmcore.r100.industrial_factor'),
            'longStalkCount' => (int) ($this->number($this->longStalkCount) ?? 0),
            'oilPricePerTon' => $this->number($this->oilPricePerTon),
        ];
    }

    /**
     * El viaje en kilos, sin importar cómo se digitó. En el R-100 los kilos se
     * escriben tal cual. Con IFS salen de los porcentajes, como en el archivo del
     * director: fruta suelta (TFS) = TF × FS y cada tipo de racimo = su % × TPR.
     *
     * @return array{looseFruit: float, ripe: float, overripe: float, unripe: float, abnormal: float, rotten: float}
     */
    private function tripKilos(): array
    {
        if ($this->activeMethod !== self::METHOD_IFS) {
            $kilos = ['looseFruit' => $this->number($this->looseFruitKilos) ?? 0.0];

            foreach (self::BUNCH_FIELDS as $field) {
                $kilos[$field] = $this->number($this->{$field}) ?? 0.0;
            }

            return $kilos;
        }

        $netWeight = max(0.0, $this->number($this->netWeight) ?? 0.0);
        $kilos = ['looseFruit' => $netWeight * ($this->number($this->looseFruitPercent) ?? 0.0) / 100];
        $bunchWeight = max(0.0, $netWeight - max(0.0, $kilos['looseFruit']));

        foreach (self::BUNCH_FIELDS as $field) {
            $kilos[$field] = $bunchWeight * ($this->number($this->{$field.'Percent'}) ?? 0.0) / 100;
        }

        return $kilos;
    }

    /**
     * Qué está mal en la fruta suelta del método elegido, o null si nada.
     */
    private function looseFruitProblem(): ?string
    {
        if ($this->activeMethod === self::METHOD_IFS) {
            $percent = $this->number($this->looseFruitPercent) ?? 0.0;

            return match (true) {
                $percent < 0 => 'El porcentaje de fruta suelta no puede ser negativo.',
                $percent >= 100 => 'La fruta suelta tiene que ser menos del 100 % del viaje.',
                default => null,
            };
        }

        $netWeight = $this->number($this->netWeight);
        $looseFruit = $this->number($this->looseFruitKilos) ?? 0.0;

        return match (true) {
            $looseFruit < 0 => 'Los kilos de fruta suelta no pueden ser negativos.',
            $netWeight !== null && $netWeight > 0 && $looseFruit >= $netWeight => 'La fruta suelta no puede pesar lo mismo o más que todo el viaje.',
            default => null,
        };
    }

    /**
     * Lo que suman los tipos de racimo que no son maduro: kilos, o % con el sufijo «Percent».
     */
    private function otherBunchesTotal(string $suffix = ''): float
    {
        return collect(self::BUNCH_FIELDS)
            ->reject(fn (string $field): bool => $field === 'ripe')
            ->sum(fn (string $field): float => max(0.0, $this->number($this->{$field.$suffix}) ?? 0.0));
    }

    private function number(string $value): ?float
    {
        return ColombianNumber::parse($value);
    }
}
