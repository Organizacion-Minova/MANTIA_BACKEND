<?php

namespace Database\Seeders;

use App\Models\CategoryGroupTools;
use App\Models\CategoryTools;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class CategoryToolsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $consumablesId = CategoryGroupTools::where('name', 'Herramientas consumibles')->value('id');
        $nonConsumablesId = CategoryGroupTools::where('name', 'Herramientas no consumibles')->value('id');

        $categories = [
            // Consumibles activas
            [
                'name' => 'Manuales',
                'description' => 'Herramientas manuales de uso general.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Abrasivos',
                'description' => 'Materiales abrasivos utilizados para desgastar, pulir y acondicionar superficies.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Lubricantes',
                'description' => 'Productos destinados a reducir la fricción y el desgaste de componentes mecánicos.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Adhesivos',
                'description' => 'Productos utilizados para unir, fijar y ensamblar diferentes materiales.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Sellantes',
                'description' => 'Materiales empleados para sellar uniones, juntas y conexiones.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Soldadura',
                'description' => 'Electrodos y materiales consumibles utilizados en procesos de soldadura.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Fijaciones',
                'description' => 'Elementos de unión como tornillos, tuercas, arandelas y pernos.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Filtros',
                'description' => 'Elementos filtrantes para sistemas de aire, aceite y combustible.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Material eléctrico',
                'description' => 'Insumos eléctricos como cables, conectores, terminales y cinta aislante.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Refrigerantes',
                'description' => 'Fluidos utilizados para controlar la temperatura de motores y sistemas industriales.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Productos químicos',
                'description' => 'Sustancias utilizadas en procesos de mantenimiento, tratamiento y conservación de equipos.',
                'status' => 'Activo',
                'category_group_id' => $consumablesId,
            ],

            // Consumibles inactivas 
            [
                'name' => 'Grasas especiales en desuso',
                'description' => 'Categoría consumible inactiva para lubricantes discontinuados.',
                'status' => 'Inactivo',
                'category_group_id' => $consumablesId,
            ],
            [
                'name' => 'Insumos de pintura retirados',
                'description' => 'Categoría consumible inactiva para recubrimientos fuera de operación.',
                'status' => 'Inactivo',
                'category_group_id' => $consumablesId,
            ],

            // No consumibles activas
            [
                'name' => 'Eléctricas',
                'description' => 'Herramientas eléctricas para trabajos de taller y campo.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'Neumáticas',
                'description' => 'Herramientas accionadas mediante aire comprimido.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De medición',
                'description' => 'Instrumentos para medición y verificación de dimensiones.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De corte',
                'description' => 'Herramientas destinadas al corte de diferentes materiales.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De perforación',
                'description' => 'Herramientas utilizadas para perforar roca, metal y otros materiales.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De sujeción',
                'description' => 'Herramientas para sujetar, ajustar y asegurar piezas.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De mantenimiento',
                'description' => 'Herramientas destinadas a labores de mantenimiento preventivo y correctivo.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De excavación',
                'description' => 'Herramientas utilizadas en trabajos de excavación y remoción de material.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'De limpieza',
                'description' => 'Herramientas destinadas a la limpieza de equipos y áreas de trabajo.',
                'status' => 'Activo',
                'category_group_id' => $nonConsumablesId,
            ],

            // No consumibles inactivas 
            [
                'name' => 'Herramientas topográficas retiradas',
                'description' => 'Categoría no consumible inactiva para equipos fuera de servicio.',
                'status' => 'Inactivo',
                'category_group_id' => $nonConsumablesId,
            ],
            [
                'name' => 'Herramientas neumáticas antiguas',
                'description' => 'Categoría no consumible inactiva para referencias reemplazadas.',
                'status' => 'Inactivo',
                'category_group_id' => $nonConsumablesId,
            ],
        ];

        foreach ($categories as $category) {
            if (! $category['category_group_id']) {
                continue;
            }

            CategoryTools::firstOrCreate(
                ['name' => $category['name']],
                [
                    'description' => $category['description'],
                    'status' => $category['status'],
                    'category_group_id' => $category['category_group_id'],
                ]
            );
        }
    }
}