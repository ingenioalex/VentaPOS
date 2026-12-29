<?php

namespace App\Support;

use App\Models\SeccionKEvento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class SeccionKEventoPrioridad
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
        foreach ($datos as $id => $orden) {
            $mapa[(int) $id] = (int) $orden;
        }

        return $mapa;
    }

    public static function estaPriorizado(int $eventoId): bool
    {
        return array_key_exists($eventoId, self::mapa());
    }

    public static function ordenDe(int $eventoId): int
    {
        return self::mapa()[$eventoId] ?? 0;
    }

    public static function marcar(SeccionKEvento $evento, bool $priorizado): void
    {
        $mapa = self::mapa();

        if (! $priorizado) {
            unset($mapa[$evento->id]);
        } else {
            $mapa[$evento->id] = (empty($mapa) ? 0 : max($mapa)) + 1;
        }

        self::guardar($mapa);
    }

    public static function ordenar(Collection $eventos): Collection
    {
        $mapa = self::mapa();

        return $eventos->sortBy(function ($evento) use ($mapa) {
            $id = (int) ($evento instanceof SeccionKEvento ? $evento->id : $evento['evento']->id);
            $modelo = $evento instanceof SeccionKEvento ? $evento : $evento['evento'];
            $orden = $mapa[$id] ?? 0;
            $fecha = $modelo->fecha?->format('Ymd') ?? '00000000';

            return sprintf(
                '%d-%s-%s-%010d',
                $orden > 0 ? 0 : 1,
                str_pad((string) (999999 - $orden), 6, '0', STR_PAD_LEFT),
                str_pad((string) (99999999 - (int) $fecha), 8, '0', STR_PAD_LEFT),
                2_000_000_000 - $id
            );
        })->values();
    }

    public static function ruta(): string
    {
        return storage_path('app/seccionk/eventos_prioridad.json');
    }

    private static function guardar(array $mapa): void
    {
        $ruta = self::ruta();
        File::ensureDirectoryExists(dirname($ruta));
        file_put_contents(
            $ruta,
            json_encode($mapa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }
}
