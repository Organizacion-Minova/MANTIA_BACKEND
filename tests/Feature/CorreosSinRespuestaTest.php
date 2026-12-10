<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AccountApprovedNotification;
use App\Notifications\NewAccountRequestNotification;
use App\Notifications\ResetCodeNotification;
use App\Notifications\VerifyAccountNotification;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Función 4: los correos salen desde no-reply y no se pueden responder. */
class CorreosSinRespuestaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndAdminSeeder::class);
        config(['mail.default' => 'array', 'mail.from.address' => 'no-reply@mantia.local', 'mail.from.name' => 'MANTIA']);
    }

    public static function correos(): array
    {
        return [
            'verificar cuenta' => [fn () => new VerifyAccountNotification()],
            'código de recuperación' => [fn () => new ResetCodeNotification('123456')],
            'cuenta aprobada' => [fn () => new AccountApprovedNotification()],
            'nueva solicitud' => [fn () => new NewAccountRequestNotification(new User(['name' => 'Ana', 'email' => 'ana@correo.com']))],
        ];
    }

    #[DataProvider('correos')]
    public function test_cada_correo_lleva_las_cabeceras_y_el_aviso_final(\Closure $crear): void
    {
        $user = User::forceCreate([
            'name' => 'Juan', 'last_name' => 'Prueba', 'email' => 'juan@correo.com',
            'password' => Hash::make('Segura123'), 'status' => 'approved', 'is_active' => true,
        ]);

        $enviados = [];
        Event::listen(MessageSent::class, function (MessageSent $evento) use (&$enviados) {
            $enviados[] = $evento->message;
        });

        $user->notify($crear());

        $this->assertCount(1, $enviados);
        $mensaje = $enviados[0];

        $this->assertSame('no-reply@mantia.local', $mensaje->getFrom()[0]->getAddress());
        $this->assertSame('no-reply@mantia.local', $mensaje->getReplyTo()[0]->getAddress());
        $this->assertSame('auto-generated', $mensaje->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        $this->assertStringContainsString('Este es un mensaje automático. Por favor no respondas a este correo.', $mensaje->getTextBody() ?? $mensaje->getHtmlBody());
    }
}
