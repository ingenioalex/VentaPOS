<?php

namespace App\Support;

use App\Models\SeccionKEvento;
use App\Models\SeccionKMovimiento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class SeccionKMovimientoEvento
{
    public static function mapa(): array
    {
        $ruta = self::ruta();
        if (! is_file($ruta)) {
            return [];
        }

        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos)) {
            return [];
        }

        $mapa = [];
        foreach ($datos as $movimientoId => $eventoId) {
            $mapa[(int) $movimientoId] = (int) $eventoId;
        }

        return $mapa;
    }

    public static function sePuedeAsignar(SeccionKMovimiento $movimiento): bool
    {
        return in_array($movimiento->tipo, [SeccionKMovimiento::TIPO_INGRESO, SeccionKMovimiento::TIPO_EGRESO], true);
    }

    public static function asignar(SeccionKMovimiento $movimiento, SeccionKEvento $evento): void
    {
        if (! self::sePuedeAsignar($movimiento)) {
            return;
        }

        $mapa = self::mapa();
        $mapa[$movimiento->id] = $evento->id;
        self::guardar($mapa);
    }

    public static function eventoDe(int $movimientoId): ?int
    {
        $eventoId = self::mapa()[$movimientoId] ?? null;

        return $eventoId ?: null;
    }

    public static function idsDeEvento(int $eventoId): array
    {
        return array_keys(array_filter(
            self::mapa(),
            fn (int $asignado) => $asignado === $eventoId
        ));
    }

    public static function idsAsignados(): array
    {
        return array_keys(self::mapa());
    }

    public static function netoDelEvento(int $eventoId): float
    {
        if (! Schema::hasTable('seccionk_movimientos')) {
            return 0.0;
        }

        $ids = self::idsDeEvento($eventoId);
        if ($ids === []) {
            return 0.0;
        }

        $movimientos = SeccionKMovimiento::query()->whereIn('id', $ids)->get();

        $egresos = (float) $movimientos->filter(fn (SeccionKMovimiento $mov) => $mov->esEgreso())->sum('monto');
        $ingresos = (float) $movimientos->filter(fn (SeccionKMovimiento $mov) => ! $mov->esEgreso())->sum('monto');

        return $egresos - $ingresos;
    }

    public static function utilizadoDelEvento(SeccionKEvento $evento): float
    {
        if ($evento->estaCerrado()) {
            return $evento->montoUtilizado();
        }

        return max($evento->montoUtilizado(), self::netoDelEvento($evento->id));
    }

    public static function movimientosDelEvento(int $eventoId, Collection $movimientos): Collection
    {
        $ids = self::idsDeEvento($eventoId);

        return $movimientos->filter(fn (SeccionKMovimiento $mov) => in_array($mov->id, $ids, true))->values();
    }

    public static function movimientosSinEvento(Collection $movimientos): Collection
    {
        $asignados = self::idsAsignados();

        return $movimientos
            ->filter(fn (SeccionKMovimiento $mov) => self::sePuedeAsignar($mov) && ! in_array($mov->id, $asignados, true))
            ->values();
    }

    public static function ruta(): string
    {
        if (app()->environment('testing')) {
            return storage_path('framework/testing/movimientos_evento.json');
        }

        return storage_path('app/seccionk/movimientos_evento.json');
    }

    private static function guardar(array $mapa): void
    {
        $ruta = self::ruta();
        File::ensureDirectoryExists(dirname($ruta));
        file_put_contents(
            $ruta,
            json_encode($mapa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }
}
