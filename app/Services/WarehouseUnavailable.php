<?php

namespace App\Services;

use RuntimeException;

/**
 * El almacén de Miami no contestó.
 *
 * Existe para no confundir "el almacén está caído" con "el paquete no ha
 * llegado". Al job le da igual —reintenta en dos horas— pero a quien
 * pregunta en la portada no: decirle que su paquete no llegó cuando en
 * realidad no sabemos es mentirle.
 */
class WarehouseUnavailable extends RuntimeException {}
