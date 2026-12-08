<?php

namespace Database\Seeders;

use App\Models\Machine;
use App\Models\Tools;
use App\Models\ToolsMachine;
use Illuminate\Database\Seeder;

class ToolsMachineSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $consumables = Tools::consumable()->get()->keyBy('code');

        if ($consumables->isEmpty()) {
            return;
        }

        $assignments = [
            // Electrobombas
            ['machine_code' => 'PT2-EL01', 'tool_code' => 'sel-2', 'stock' => 6, 'observations' => 'Cinta de teflón para uniones roscadas y conexiones hidráulicas.'],
            ['machine_code' => 'PT2-EL01', 'tool_code' => 'ele-2', 'stock' => 12, 'observations' => 'Terminales eléctricos para mantenimiento de conexión de motor.'],
            ['machine_code' => 'PT2-EL02', 'tool_code' => 'sel-1', 'stock' => 4, 'observations' => 'Sellante industrial para juntas y protección contra humedad.'],
            ['machine_code' => 'PT2-EL03', 'tool_code' => 'lub-1', 'stock' => 5, 'observations' => 'Grasa multipropósito para rodamientos y puntos de engrase.'],

            // Compresores
            ['machine_code' => 'PM-CO1', 'tool_code' => 'fil-2', 'stock' => 4, 'observations' => 'Filtro de aire para admisión del compresor.'],
            ['machine_code' => 'PM-CO1', 'tool_code' => 'fil-1', 'stock' => 4, 'observations' => 'Filtro de aceite para mantenimiento periódico del compresor.'],
            ['machine_code' => 'PM-CO1', 'tool_code' => 'lub-2', 'stock' => 6, 'observations' => 'Lubricante para componentes y accionamientos mecánicos.'],
            ['machine_code' => 'PM-CO2', 'tool_code' => 'fil-2', 'stock' => 3, 'observations' => 'Filtro de aire de repuesto para compresor.'],
            ['machine_code' => 'PM-CO2', 'tool_code' => 'ref-1', 'stock' => 5, 'observations' => 'Refrigerante para control térmico de operación.'],

            // Ventiladores
            ['machine_code' => 'PM-VE-06', 'tool_code' => 'ele-1', 'stock' => 3, 'observations' => 'Cable eléctrico para acometida y revisiones de tablero.'],
            ['machine_code' => 'PM-VE-06', 'tool_code' => 'fij-1', 'stock' => 20, 'observations' => 'Pernos hexagonales para anclaje y soportes del ventilador.'],
            ['machine_code' => 'PM-VE-07', 'tool_code' => 'fij-2', 'stock' => 20, 'observations' => 'Tuercas de seguridad para uniones sujetas a vibración.'],
            ['machine_code' => 'PM-VE-08', 'tool_code' => 'fij-1', 'stock' => 12, 'observations' => 'Pernos hexagonales para revisión de anclajes y carcasa.'],
            ['machine_code' => 'T1-VE01', 'tool_code' => 'lub-1', 'stock' => 4, 'observations' => 'Grasa industrial para rodamientos del ventilador soplante.'],
            ['machine_code' => 'T2-VE02', 'tool_code' => 'ele-2', 'stock' => 10, 'observations' => 'Terminales eléctricos para mantenimiento de conexión.'],
            ['machine_code' => 'T2-VE03', 'tool_code' => 'lub-2', 'stock' => 5, 'observations' => 'Lubricante para componentes mecánicos del ventilador.'],
            ['machine_code' => 'T3-VE04', 'tool_code' => 'quim-2', 'stock' => 3, 'observations' => 'Limpiador de contactos eléctricos para bornes y conexiones.'],
            ['machine_code' => 'T3-VE05', 'tool_code' => 'ele-1', 'stock' => 4, 'observations' => 'Cable eléctrico para revisiones y conexiones del ventilador.'],

            // Malacate
            ['machine_code' => 'PM-M01', 'tool_code' => 'lub-2', 'stock' => 8, 'observations' => 'Lubricante para mantenimiento y cuidado de componentes mecánicos.'],
            ['machine_code' => 'PM-M01', 'tool_code' => 'lub-1', 'stock' => 6, 'observations' => 'Grasa multipropósito para puntos de engrase y articulaciones.'],
            ['machine_code' => 'PM-M01', 'tool_code' => 'fij-1', 'stock' => 16, 'observations' => 'Pernos hexagonales para revisión estructural y anclajes.'],
        ];

        foreach ($assignments as $item) {
            $machine = Machine::where('code', $item['machine_code'])->first();
            $tool = $consumables->get($item['tool_code']);

            if (! $machine || ! $tool) {
                continue;
            }

            ToolsMachine::firstOrCreate(
                [
                    'machine_id' => $machine->id,
                    'tool_id' => $tool->id,
                ],
                [
                    'brand' => $machine->brand ?? 'Genérica',
                    'stock' => $item['stock'],
                    'observations' => $item['observations'],
                ]
            );
        }
    }
}