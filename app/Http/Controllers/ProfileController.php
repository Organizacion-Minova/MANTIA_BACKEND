<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use App\Support\ReglasUsuario;

class ProfileController extends Controller
{
    // Datos personales y foto del propio usuario. El correo y el rol no se editan aquí.
    public function update(Request $request)
    {
        $user = $request->user();

        ReglasUsuario::normalizar($request);
        $tipo = is_string($request->input('document_type')) ? $request->input('document_type') : null;

        $datos = $request->validate([
            'name' => ReglasUsuario::nombre(),
            'last_name' => ReglasUsuario::nombre(),
            'document_type' => ReglasUsuario::tipoDocumento(),
            'document_number' => ReglasUsuario::numeroDocumento($tipo, $user->id),
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'remove_photo' => 'nullable|boolean',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
            'remove_signature' => 'nullable|boolean',
        ], ReglasUsuario::mensajes($tipo) + [
            'photo.image' => 'El archivo debe ser una imagen.',
            'photo.mimes' => 'La foto debe ser JPG, PNG o WEBP.',
            'photo.max' => 'La foto no puede superar los 2 MB.',
            'signature.image' => 'La firma debe ser una imagen.',
            'signature.mimes' => 'La firma debe ser PNG o JPG.',
            'signature.max' => 'La firma no puede superar los 2 MB.',
        ]);

        $user->name = $datos['name'];
        $user->last_name = $datos['last_name'];
        $user->document_type = $datos['document_type'];
        $user->document_number = $datos['document_number'];

        if ($request->hasFile('photo')) {
            $nueva = $request->file('photo')->store('avatars', 'public');
            if ($user->photo_path) {
                Storage::disk('public')->delete($user->photo_path);
            }
            $user->photo_path = $nueva;
        } elseif ($request->boolean('remove_photo') && $user->photo_path) {
            Storage::disk('public')->delete($user->photo_path);
            $user->photo_path = null;
        }

        if ($request->hasFile('signature')) {
            $nuevaFirma = $request->file('signature')->store('signatures', 'public');
            if ($user->signature_path) {
                Storage::disk('public')->delete($user->signature_path);
            }
            $user->signature_path = $nuevaFirma;
        } elseif ($request->boolean('remove_signature') && $user->signature_path) {
            Storage::disk('public')->delete($user->signature_path);
            $user->signature_path = null;
        }

        $user->save();

        return response()->json([
            'message' => 'Perfil actualizado correctamente.',
            'user' => $user->fresh(),
        ]);
    }

    // Cambio de contraseña: exige la contraseña actual.
    public function password(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => [...ReglasUsuario::contrasena('La nueva contraseña'), 'confirmed', 'different:current_password'],
        ], [
            'current_password.required' => 'Escribe tu contraseña actual.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
            'password.required' => 'Escribe la nueva contraseña.',
            'password.confirmed' => 'La confirmación no coincide con la nueva contraseña.',
            'password.different' => 'La nueva contraseña debe ser diferente a la actual.',
        ]);

        $user = $request->user();
        $user->password = Hash::make($request->password);
        $user->save();

        // Cierra las demás sesiones abiertas de esta cuenta (si las sesiones están en la base de datos)
        try {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'Contraseña actualizada correctamente.']);
    }

    public function signature(Request $request)
    {
        $usuario = $request->user();

        if (!$usuario || !$usuario->signature_path) {
            return response()->json(['message' => 'Firma no configurada.'], 404);
        }

        if (!Storage::disk('public')->exists($usuario->signature_path)) {
            return response()->json(['message' => 'Archivo de firma no encontrado.'], 404);
        }

        $rutaCompleta = Storage::disk('public')->path($usuario->signature_path);
        $mime = mime_content_type($rutaCompleta) ?: 'image/png';

        return response()->file($rutaCompleta, [
            'Content-Type' => $mime,
        ]);
    }
}
