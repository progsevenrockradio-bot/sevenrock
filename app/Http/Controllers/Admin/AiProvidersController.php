<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiProviderConnection;
use App\Services\AiProviderCredential;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AiProvidersController extends Controller
{
    public function index(): View
    {
        return view('admin.ai-providers', [
            'groqConnected' => (bool) AiProviderCredential::keyForGroq(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        // Laravel excludes "password" from validation flash data. Never reflect a key.
        $data = $request->validate([
            'password' => ['required', 'string', 'regex:/^gsk_[A-Za-z0-9_-]{20,250}$/D'],
            'free_plan' => ['accepted'],
        ], [
            'password.required' => 'Introduce la clave de Groq en el campo privado.',
            'password.regex' => 'La clave de Groq no tiene el formato esperado.',
            'free_plan.accepted' => 'Confirma que la cuenta utiliza el plan gratuito.',
        ]);

        AiProviderConnection::query()->updateOrCreate(['provider' => 'groq'], [
            'api_key' => $data['password'], 'free_plan_confirmed' => true,
        ]);

        return redirect()->route('admin.ai-providers.index')
            ->with('status', 'Clave de Groq guardada de forma privada. Ya está disponible como respaldo; falta comprobar una respuesta real.');
    }
}
