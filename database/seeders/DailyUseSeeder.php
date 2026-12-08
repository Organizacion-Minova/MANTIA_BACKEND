<?php

namespace Database\Seeders;

use App\Models\DailyUse;
use App\Models\Machine;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class DailyUseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $machines = Machine::orderBy('id')->take(5)->get();

        if ($machines->isEmpty()) {
            return;
        }

        $shifts = [
            ['06:30', '15:00'],
            ['07:00', '16:00'],
            ['07:30', '16:30'],
            ['08:00', '17:00'],
            ['08:30', '17:30'],
        ];

        $responsibles = [
            'Técnicos mina',
            'Jefe de mina',
            'Operador de maquinaria',
        ];

        $startDate = Carbon::now()->subDays(14);

        foreach ($machines as $mIndex => $machine) {
            for ($day = 0; $day < 12; $day++) {
                $date = $startDate->copy()->addDays($day)->toDateString();
                [$start, $end] = $shifts[($mIndex + $day) % count($shifts)];
                $isMaintenance = (($mIndex + $day) % 6 === 0);

                DailyUse::firstOrCreate(
                    [
                        'machine_id' => $machine->id,
                        'date' => $date,
                    ],
                    [
                        'operating_status' => $isMaintenance ? 'No' : 'Si',
                        'operation_start' => $start,
                        'operation_end' => $end,
                        'responsible' => $responsibles[($mIndex + $day) % count($responsibles)],
                        'observations' => $isMaintenance
                            ? 'Jornada con mantenimiento preventivo programado.'
                            : 'Operación normal durante el turno.',
                    ]
                );
            }
        }
    }
}