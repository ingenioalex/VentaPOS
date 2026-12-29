<?php

namespace Tests\Feature;

use App\Models\SeccionKEvento;
use App\Models\SeccionKParticipacion;
use App\Models\SeccionKPromocion;
use App\Models\SeccionKUsuario;
use App\Support\SeccionKEventoPrioridad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SeccionKEventoPrioridadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiarPrioridad();
    }

    protected function tearDown(): void
    {
        $this->limpiarPrioridad();
        parent::tearDown();
    }

    public function test_priorizar_un_evento_lo_coloca_al_inicio_sin_tocar_tablas(): void
    {
        $admin = $this->admin();
        $viejo = $this->evento('Partido de Fútbol', '2026-10-21');
        $nuevo = $this->evento('Asado de confraternidad', '2026-12-01');
        $antesEventos = SeccionKEvento::orderBy('id')->get(['id', 'nombre', 'fecha', 'monto', 'tipo', 'activo'])->toArray();

        $this->actingAs($admin, 'seccionk')
            ->get(route('seccionk.admin.eventos.index', ['tipo' => 'evento']))
            ->assertOk()
            ->assertSeeInOrder(['Asado de confraternidad', 'Partido de Fútbol'])
            ->assertSee('Priorizar y colocar al inicio');

        $this->actingAs($admin, 'seccionk')
            ->from(route('seccionk.admin.eventos.index', ['tipo' => 'evento']))
            ->post(route('seccionk.admin.eventos.prioridad', $viejo), ['priorizado' => 1, 'tipo' => 'evento'])
            ->assertRedirect(route('seccionk.admin.eventos.index', ['tipo' => 'evento']));

        $this->actingAs($admin, 'seccionk')
            ->get(route('seccionk.admin.eventos.index', ['tipo' => 'evento']))
            ->assertOk()
            ->assertSee('Evento priorizado. Queda al inicio de la lista.')
            ->assertSeeInOrder(['Partido de Fútbol', 'Asado de confraternidad']);

        $this->assertTrue($viejo->fresh()->estaPriorizado());
        $this->assertFalse($nuevo->fresh()->estaPriorizado());
        $this->assertFileExists(SeccionKEventoPrioridad::ruta());
        $this->assertFalse(Schema::hasTable('seccionk_eventos_prioridad'));
        $this->assertSame(
            $antesEventos,
            SeccionKEvento::orderBy('id')->get(['id', 'nombre', 'fecha', 'monto', 'tipo', 'activo'])->toArray()
        );

        $this->actingAs($admin, 'seccionk')
            ->post(route('seccionk.admin.eventos.prioridad', $viejo), ['priorizado' => 0, 'tipo' => 'evento'])
            ->assertRedirect(route('seccionk.admin.eventos.index', ['tipo' => 'evento']));

        $this->actingAs($admin, 'seccionk')
            ->get(route('seccionk.admin.eventos.index', ['tipo' => 'evento']))
            ->assertOk()
            ->assertSeeInOrder(['Asado de confraternidad', 'Partido de Fútbol']);
    }

    public function test_el_reporte_del_evento_lista_primero_a_quien_participo(): void
    {
        $evento = $this->datosParticipantes();
        $admin = $this->admin();
        $antes = SeccionKParticipacion::orderBy('id')->get(['id', 'promocion_id', 'evento_id', 'participo', 'pago'])->toArray();

        $this->actingAs($admin, 'seccionk')
            ->get(route('seccionk.admin.eventos.detalle', $evento))
            ->assertOk()
            ->assertSeeInOrder([
                'Participaron',
                'Yuri Vargas Lazo',
                'Resto de promociones',
                'Ana López Díaz',
            ]);

        $this->actingAs($admin, 'seccionk')
            ->get(route('seccionk.admin.eventos.participantes', $evento))
            ->assertOk()
            ->assertSeeInOrder([
                'Participaron',
                'Yuri Vargas Lazo',
                'Resto de promociones',
                'Ana López Díaz',
            ]);

        $this->assertSame(
            $antes,
            SeccionKParticipacion::orderBy('id')->get(['id', 'promocion_id', 'evento_id', 'participo', 'pago'])->toArray()
        );
        $this->assertFalse(Schema::hasTable('seccionk_eventos_prioridad'));
    }

    public function test_invitado_no_prioriza_eventos(): void
    {
        $evento = $this->evento('Partido de Fútbol', '2026-10-21');

        $this->post(route('seccionk.admin.eventos.prioridad', $evento), ['priorizado' => 1])
            ->assertRedirect(route('seccionk.admin.login'));
        $this->assertFalse($evento->fresh()->estaPriorizado());
    }

    private function datosParticipantes(): SeccionKEvento
    {
        $yuri = $this->promocion('42867691', 'Yuri', 'Vargas', 'Lazo');
        $ana = $this->promocion('87654321', 'Ana', 'López', 'Díaz');
        $evento = $this->evento('Partido de Fútbol', '2026-10-21');

        SeccionKParticipacion::create([
            'promocion_id' => $yuri->id,
            'evento_id' => $evento->id,
            'pago' => true,
            'participo' => true,
            'monto_aportado' => 5,
        ]);
        SeccionKParticipacion::create([
            'promocion_id' => $ana->id,
            'evento_id' => $evento->id,
            'pago' => false,
            'participo' => false,
            'monto_aportado' => 0,
        ]);

        return $evento;
    }

    private function admin(): SeccionKUsuario
    {
        return SeccionKUsuario::create([
            'usuario' => 'admin',
            'password' => 'seccionk2026',
            'nombre' => 'Administrador',
            'activo' => true,
        ]);
    }

    private function promocion(string $dni, string $nombre, string $paterno, string $materno): SeccionKPromocion
    {
        return SeccionKPromocion::create([
            'dni' => $dni,
            'nombre' => $nombre,
            'apellido_paterno' => $paterno,
            'apellido_materno' => $materno,
            'participa_cuotas' => true,
            'activo' => true,
        ]);
    }

    private function evento(string $nombre, string $fecha): SeccionKEvento
    {
        return SeccionKEvento::create([
            'nombre' => $nombre,
            'fecha' => $fecha,
            'monto' => 5,
            'tipo' => 'evento',
            'activo' => true,
        ]);
    }

    private function limpiarPrioridad(): void
    {
        $ruta = storage_path('app/seccionk/eventos_prioridad.json');
        if (is_file($ruta)) {
            unlink($ruta);
        }
    }
}
