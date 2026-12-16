<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Un ajuste editable desde administración. */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Los ajustes que existen, con lo que valen si nadie los tocó.
     *
     * La lista vive acá y no en la base: así un ajuste nuevo llega con el
     * código y no hay que acordarse de insertarlo a mano en producción.
     */
    public const DEFAULTS = [
        'whatsapp_location_message' => "¡Hola, [nombre]! Le escribo de Tikabox.\n\n".
            "Estamos preparando la entrega de tu paquete. ¿Me compartís tu ubicación para llegarte bien el día que salgamos? :)\n\n".
            '¡Gracias!',

        /**
         * Si el cron puede sincronizar con el almacén de Miami.
         *
         * Apagado corta toda la conexión con 305 —el reloj, el botón de
         * administración y la consulta de la portada—, no solo el reloj.
         * Lo que sigue vivo es anotar la llegada a mano, que no sale a
         * preguntarle nada a nadie.
         */
        'logistics_sync_enabled' => '1',
    ];

    /**
     * Los ajustes de sí o no.
     *
     * La tabla guarda texto, así que un apagado viaja como "0". En
     * JavaScript ese "0" es verdadero, y la pantalla terminaba pintando
     * "Activa" lo que estaba apagado. Se convierten acá, de una vez, para
     * que nadie más tenga que acordarse.
     */
    public const BOOLEANS = ['logistics_sync_enabled'];

    /** Un ajuste de sí o no, leído como booleano. */
    public static function enabled(string $key): bool
    {
        return (bool) (static::values()[$key] ?? false);
    }

    /**
     * Todos los ajustes, con los valores por defecto donde no hay nada.
     *
     * No se llama all() porque ese nombre ya es de Eloquent y significa otra
     * cosa: quien lo lea esperaría una colección de modelos.
     *
     * @return array<string, string|bool>
     */
    public static function values(): array
    {
        $values = [
            ...self::DEFAULTS,
            ...static::query()->pluck('value', 'key')->all(),
        ];

        foreach (self::BOOLEANS as $key) {
            $values[$key] = filter_var($values[$key] ?? false, FILTER_VALIDATE_BOOL);
        }

        return $values;
    }
}
