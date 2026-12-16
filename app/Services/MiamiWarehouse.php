<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Le pregunta al almacén de Miami si una caja ya llegó.
 *
 * El almacén no tiene API: tiene una página que devuelve HTML armado para
 * que lo lea una persona. De toda esa respuesta solo nos sirve una línea,
 * la de "Paquete recibido en almacen", porque es la única que significa algo
 * para nosotros y la única que no les hemos visto cambiar de forma. El resto
 * de los bloques aparecen, desaparecen y cambian de texto entre consultas,
 * así que leerlos sería construir sobre arena.
 */
class MiamiWarehouse
{
    /**
     * Cuándo llegó la caja al almacén, o null si todavía no está.
     *
     * Null es "no está" y también "no pudimos averiguarlo": para quien
     * llama es lo mismo, porque en los dos casos la prealerta se queda
     * esperando y se vuelve a consultar en la siguiente corrida.
     */
    public function arrivedAt(string $tracking): ?Carbon
    {
        try {
            return $this->arrivedAtOrFail($tracking);
        } catch (WarehouseUnavailable) {
            // Al job le sirve seguir con el resto de la tanda: este número
            // se vuelve a intentar en la próxima corrida.
            return null;
        }
    }

    /**
     * Igual, pero distingue "no llegó" de "no pudimos preguntar".
     *
     * Null significa que el almacén contestó y el paquete no está. Si no
     * contestó, revienta: quien pregunte decide qué decirle a la persona.
     *
     * @throws WarehouseUnavailable
     */
    public function arrivedAtOrFail(string $tracking): ?Carbon
    {
        return $this->parseArrival($this->ask($tracking));
    }

    /**
     * La consulta cruda.
     *
     * @throws WarehouseUnavailable si el almacén no contestó o contestó mal.
     */
    private function ask(string $tracking): string
    {
        try {
            $response = Http::timeout((int) config('tikabox.logistics.timeout'))
                ->asMultipart()
                ->post((string) config('tikabox.logistics.url'), [
                    ['name' => 'number_tracking', 'contents' => $tracking],
                ]);
        } catch (\Throwable $exception) {
            Log::warning('No se pudo consultar el almacén de Miami.', [
                'tracking' => $tracking,
                'error' => $exception->getMessage(),
            ]);

            throw new WarehouseUnavailable('El almacén de Miami no contestó.', 0, $exception);
        }

        if ($response->failed()) {
            Log::warning('El almacén de Miami respondió con error.', [
                'tracking' => $tracking,
                'status' => $response->status(),
            ]);

            throw new WarehouseUnavailable('El almacén de Miami respondió con error.');
        }

        return $response->body();
    }

    /**
     * Saca la fecha de llegada del HTML del almacén.
     *
     * Se busca el texto y no la estructura: las clases y las etiquetas de
     * esos div cambian solas, pero el rótulo "Paquete recibido en almacen"
     * y el "Fecha:" que lo sigue se han mantenido. Público para poder
     * probarlo con respuestas reales sin salir a la red.
     */
    public function parseArrival(string $html): ?Carbon
    {
        // Las etiquetas se quitan antes de buscar: así da igual si el rótulo
        // viene en <b>, en <strong> o pelado, que es algo que ya les cambió.
        $text = html_entity_decode(strip_tags($html, ''), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        // "Paquete recibido en almacen: TBA123 - Fecha: 12/07/2026 10:59 AM"
        // El acento de "almacén" es opcional porque lo escriben de las dos
        // formas, y entre el rótulo y la fecha puede venir cualquier cosa.
        $found = preg_match(
            '/Paquete\s+recibido\s+en\s+almac[eé]n\s*:(.*?)Fecha\s*:\s*'.
            '(\d{1,2}\/\d{1,2}\/\d{4}(?:\s+\d{1,2}:\d{2}(?:\s*[AaPp]\.?\s?[Mm]\.?)?)?)/u',
            $text,
            $matches,
        );

        if (! $found) {
            return null;
        }

        return $this->parseMoment($matches[2]) ?? Carbon::now();
    }

    /**
     * La fecha del almacén, en la hora de ellos.
     *
     * Viene sin zona horaria. El almacén está en Miami, así que se lee en
     * la hora de Miami y se guarda en la nuestra: sin esto, una caja
     * recibida a las 11 de la noche allá quedaría con fecha del día
     * siguiente acá, o al revés.
     */
    private function parseMoment(string $raw): ?Carbon
    {
        $clean = str_replace(['.', '  '], ['', ' '], trim($raw));
        $zone = 'America/New_York';

        $formats = [
            (string) config('tikabox.logistics.date_format'),
            'm/d/Y h:i A',
            'm/d/Y H:i',
            'm/d/Y',
        ];

        foreach ($formats as $format) {
            try {
                $moment = Carbon::createFromFormat($format, $clean, $zone);
            } catch (\Throwable) {
                continue;
            }

            // createFromFormat acepta un 13 como mes y lo corre al año
            // siguiente en vez de fallar, así que se descarta lo que no
            // pueda ser: una llegada no puede ser del futuro.
            if ($moment && ! $moment->isFuture()) {
                return $moment->setTimezone(config('app.timezone'));
            }
        }

        Log::warning('El almacén de Miami mandó una fecha que no entendimos.', [
            'fecha' => $raw,
        ]);

        return null;
    }
}
