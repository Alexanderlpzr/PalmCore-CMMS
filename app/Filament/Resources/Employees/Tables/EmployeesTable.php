<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Domain\HumanResources\Enums\EmployeeDocumentType;
use App\Domain\HumanResources\Enums\EmploymentStatus;
use App\Domain\HumanResources\Support\EmployeeProfileOptions as Options;
use App\Filament\Resources\Employees\EmployeeQrActions;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EmployeesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('last_name')
            ->recordUrl(fn (Employee $record): ?string => EmployeeResource::fileUrl($record))
            // Cómo quedó ordenada, filtrada y buscada la tabla se recuerda para la
            // próxima visita: quien organiza el personal por antigüedad lo hace todos
            // los días, y volver a ordenarlo en cada entrada es trabajo repetido.
            ->persistSortInSession()
            ->persistFiltersInSession()
            ->persistSearchInSession()
            // Agrupar es la otra forma de organizar: en vez de ordenar una lista larga,
            // partirla por área o por cargo y plegar lo que no interesa. Sin grupo por
            // omisión: lo elige quien mira.
            ->groups([
                Group::make('area_specific')
                    ->label('Área específica')
                    ->getTitleFromRecordUsing(fn (Employee $record): string => Options::SPECIFIC_AREAS[$record->area_specific] ?? 'Sin área')
                    ->collapsible(),
                Group::make('area')
                    ->label('Área')
                    ->getTitleFromRecordUsing(fn (Employee $record): string => Options::AREAS[$record->area] ?? 'Sin área')
                    ->collapsible(),
                Group::make('position')
                    ->label('Cargo')
                    ->getTitleFromRecordUsing(fn (Employee $record): string => $record->position ?? 'Sin cargo')
                    ->collapsible(),
                Group::make('status')
                    ->label('Estado')
                    ->getTitleFromRecordUsing(fn (Employee $record): string => $record->status?->label() ?? '—')
                    ->collapsible(),
            ])
            // «Carpeta» necesita el tipo de cada documento y «Carné» el QR activo. Sin
            // cargarlos aquí, cada fila los pedía por separado, y con la carga perezosa
            // prohibida fuera de producción la lista ni siquiera abría.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'documents:id,employee_id,document_type',
                'qrCode',
            ]))
            // Cargo | Código | Nombre | Documento: así lo lee talento humano, que busca
            // primero por puesto —«¿quién está de operario de proceso?»— y después por
            // persona. El documento es la llave, pero casi nunca es lo primero que se mira.
            ->columns([
                TextColumn::make('position')
                    ->label('Cargo')
                    ->description(fn (Employee $record): ?string => Options::SPECIFIC_AREAS[$record->area_specific] ?? null)
                    ->searchable()
                    ->sortable()
                    ->limitWithTooltip(30),
                TextColumn::make('employee_code')
                    ->label('Código')
                    ->description(fn (Employee $record): ?string => $record->company_code)
                    ->searchable(['employee_code', 'company_code'])
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('full_name')
                    ->label('Nombre')
                    ->getStateUsing(fn (Employee $record): string => $record->fullName())
                    ->searchable(['first_name', 'last_name'])
                    ->sortable(['last_name']),
                TextColumn::make('document_number')
                    ->label('Documento')
                    ->searchable()
                    ->sortable()
                    ->alignEnd(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (EmploymentStatus $state): string => $state->label())
                    ->color(fn (EmploymentStatus $state): string => $state->color()),
                // Cuántos de los once documentos obligatorios tiene la carpeta. Solo lo ve
                // quien puede abrirla: a portería no le dice nada.
                TextColumn::make('documents_progress')
                    ->label('Carpeta')
                    ->badge()
                    ->getStateUsing(fn (Employee $record): string => $record->requiredDocumentsProgress())
                    ->color(fn (Employee $record): string => match (count($record->missingRequiredDocuments())) {
                        0 => 'success',
                        count(EmployeeDocumentType::required()) => 'danger',
                        default => 'warning',
                    })
                    ->tooltip(fn (Employee $record): ?string => ($missing = $record->missingRequiredDocuments())
                        ? 'Faltan: '.collect($missing)->map->shortLabel()->implode(', ')
                        : null)
                    ->visible(fn (): bool => auth()->user()?->can('viewAny', EmployeeDocument::class) ?? false)
                    ->toggleable(),
                // Hasta cuándo va el contrato a término fijo; en rojo si vence en 30 días.
                TextColumn::make('contract_end_date')
                    ->label('Fin de contrato')
                    ->date('d/m/Y')
                    ->color(fn (Employee $record): ?string => $record->contractEndsWithin(30) ? 'danger' : null)
                    ->description(fn (Employee $record): ?string => $record->contractEndsWithin(30)
                        ? 'Vence '.$record->contract_end_date->diffForHumans()
                        : null)
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                // Ordenando por aquí sale la lista por antigüedad: ascendente, del más
                // antiguo al más reciente.
                TextColumn::make('hire_date')
                    ->label('Ingreso')
                    ->date('d/m/Y')
                    ->description(fn (Employee $record): ?string => $record->hire_date
                        ? $record->hire_date->diffForHumans(now(), ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1]).' en la empresa'
                        : null)
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('phone')
                    ->label('Celular')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                // La columna que más se va a mirar cuando algo no cuadre en las horas.
                IconColumn::make('excluded_from_overtime')
                    ->label('Sin extras')
                    ->boolean()
                    ->tooltip('Dirección, confianza y manejo: no causa horas extras ni recargos.')
                    ->toggleable(),
                TextColumn::make('base_salary')
                    ->label('Salario básico')
                    ->money('COP', locale: 'es_CO', decimalPlaces: 0)
                    ->alignEnd()
                    ->sortable()
                    // El sueldo solo lo ve quien tiene ese permiso, aparte de `employees.view`.
                    // `viewAnySalary` y no `viewSalary`: aquí no hay un empleado concreto.
                    ->visible(fn (): bool => auth()->user()?->can('viewAnySalary', Employee::class) ?? false)
                    ->toggleable(),
                IconColumn::make('qrCode')
                    ->label('Carné')
                    ->boolean()
                    ->getStateUsing(fn (Employee $record): bool => $record->qrCode !== null)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(EmploymentStatus::options())
                    ->default(EmploymentStatus::Activo->value),

                SelectFilter::make('area')
                    ->label('Área')
                    ->options(array_map(fn (array $group): string => $group['label'], Options::AREA_GROUPS))
                    ->query(fn (Builder $query, array $data): Builder => isset(Options::AREA_GROUPS[$data['value'] ?? ''])
                        ? $query->whereIn('area_specific', Options::AREA_GROUPS[$data['value']]['specific'])
                        : $query),

                SelectFilter::make('area_specific')
                    ->label('Área específica')
                    ->options(Options::SPECIFIC_AREAS),

                TernaryFilter::make('excluded_from_overtime')
                    ->label('No causa horas extras'),

                // Por tipos distintos y no por filas: dos exámenes médicos no reemplazan
                // al contrato que falta.
                Filter::make('carpeta_incompleta')
                    ->label('Carpeta incompleta')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where(
                        DB::table('hr_employee_documents')
                            ->selectRaw('count(distinct document_type)')
                            ->whereColumn('employee_id', 'hr_employees.id')
                            ->whereNull('deleted_at')
                            ->whereIn('document_type', array_map(
                                fn (EmployeeDocumentType $type): string => $type->value,
                                EmployeeDocumentType::required(),
                            )),
                        '<',
                        count(EmployeeDocumentType::required()),
                    )),

                // Los cumpleaños del mes: el Excel tenía dos columnas, DÍA y MES, solo
                // para poder filtrar esto.
                // El preaviso: un contrato fijo que no se renueva se avisa con 30 días.
                // Los dos huecos que el tablero de Talento Humano señala: sin salario no
                // se liquida, sin carné no se marca en la puerta.
                Filter::make('sin_salario')
                    ->label('Sin salario')
                    ->toggle()
                    ->visible(fn (): bool => auth()->user()?->can('viewAnySalary', Employee::class) ?? false)
                    ->query(fn (Builder $query): Builder => $query->where(fn (Builder $q): Builder => $q->whereNull('base_salary')->orWhere('base_salary', '<=', 0))),

                Filter::make('sin_carne')
                    ->label('Sin carné QR')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereDoesntHave('qrCode')),

                Filter::make('contrato_por_vencer')
                    ->label('Contrato fijo vence en 30 días')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query
                        ->where('contract_type', 'fijo')
                        ->whereBetween('contract_end_date', [plant_today()->toDateString(), plant_today()->addDays(30)->toDateString()])),

                Filter::make('cumple_este_mes')
                    ->label('Cumple años este mes')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereMonth('birth_date', plant_now()->month)),
            ])
            ->recordActions([
                ViewAction::make()->visible(fn (Employee $record): bool => ! EmployeeResource::canEdit($record) && EmployeeResource::can('viewFile', $record)),
                EditAction::make(),

                // La imagen del QR, para pegarla en el carné que ya usa la empresa.
                // «Reemitir carné» ya no está aquí: vive en la ficha, apartado «Carné»,
                // con motivo y cédula, lejos de este botón (ver EmployeeQrActions).
                Action::make('descargarQr')
                    ->label('Descargar QR')
                    ->iconButton()
                    ->tooltip('Descargar el QR del carné')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->authorize(fn (Employee $record): bool => auth()->user()?->can('manageQrCode', $record) ?? false)
                    ->visible(fn (Employee $record): bool => $record->qrCode !== null)
                    ->action(fn (Employee $record) => EmployeeQrActions::downloadFor($record)),

            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
