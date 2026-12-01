<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use App\Models\MachineCategory;

class MachineCategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $categories = MachineCategory::all();
        return response()->json($categories);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validado = $request->validate([
            'name' => 'required|string|max:255|unique:machine_category,name',
            'description' => 'nullable|string',
        ],[
            'name.required' => 'El nombre es obligatorio.',
            'name.string' => 'El nombre debe ser texto.',
            'name.max' => 'El nombre no puede superar los 255 caracteres.',
            'name.unique' => 'Ya existe una categoría de máquinas con este nombre.',
            'description.string' => 'La descripción debe ser texto.',
        ]);

        $categoria = MachineCategory::create($validado);

        return response()->json($categoria, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $categoria = MachineCategory::findOrFail($id);

        $validado = $request->validate([
            'name' => 'required|string|max:255|unique:machine_category,name,' . $categoria->id    ,
            'description' => 'nullable|string',
            'status' => 'required|in:active,inactive',
        ],[
            'name.required' => 'El nombre es obligatorio.',
            'name.string' => 'El nombre debe ser texto.',
            'name.max' => 'El nombre no puede superar los 255 caracteres.',
            'name.unique' => 'Ya existe una categoría de máquinas con este nombre.',
            'description.string' => 'La descripción debe ser texto.',
            'status.required' => 'El estado es obligatorio.',
            'status.in' => 'El estado seleccionado no es válido.',
        ]);

        $categoria->update($validado);

        return response()->json($categoria);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $categoria = MachineCategory::findOrFail($id);
        try {
            // Transacción propia: en PostgreSQL un error deja inservible la transacción que lo contiene
            DB::transaction(fn () => $categoria->delete());
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23503', '23000'], true)) {
                return response()->json(['message' => 'No se puede eliminar la categoría porque tiene máquinas o formatos asociados.'], 422);
            }
            throw $e;
        }

        return response()->json(['message' => 'Categoría eliminada correctamente']);
    }
}