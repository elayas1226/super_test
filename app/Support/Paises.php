<?php

namespace App\Support;

/**
 * Países para el selector de Empresas.
 *
 * La llave es el código ISO 3166-1 alfa-2 (dos letras), que es lo que se
 * guarda en `empresas.pais`, igual que en el CMMS (cmms_test): CL, CO, BO…
 * El valor es el nombre en español, que es lo que se muestra en pantalla.
 *
 * Para agregar un país basta con sumar una línea 'XX' => 'Nombre'.
 */
class Paises
{
    /** @var array<string, string> código ISO => nombre (ordenados por nombre) */
    private const LISTA = [
        'AG' => 'Antigua y Barbuda',
        'AR' => 'Argentina',
        'BS' => 'Bahamas',
        'BB' => 'Barbados',
        'BZ' => 'Belice',
        'BO' => 'Bolivia',
        'BR' => 'Brasil',
        'CA' => 'Canadá',
        'CL' => 'Chile',
        'CO' => 'Colombia',
        'CR' => 'Costa Rica',
        'CU' => 'Cuba',
        'DM' => 'Dominica',
        'EC' => 'Ecuador',
        'SV' => 'El Salvador',
        'ES' => 'España',
        'US' => 'Estados Unidos',
        'GD' => 'Granada',
        'GT' => 'Guatemala',
        'GY' => 'Guyana',
        'HT' => 'Haití',
        'HN' => 'Honduras',
        'JM' => 'Jamaica',
        'MX' => 'México',
        'NI' => 'Nicaragua',
        'PA' => 'Panamá',
        'PY' => 'Paraguay',
        'PE' => 'Perú',
        'DO' => 'República Dominicana',
        'KN' => 'San Cristóbal y Nieves',
        'VC' => 'San Vicente y las Granadinas',
        'LC' => 'Santa Lucía',
        'SR' => 'Surinam',
        'TT' => 'Trinidad y Tobago',
        'UY' => 'Uruguay',
        'VE' => 'Venezuela',
    ];

    /**
     * Todos los países, código => nombre (para el select).
     *
     * @return array<string, string>
     */
    public static function todos(): array
    {
        return self::LISTA;
    }

    /**
     * Solo los códigos válidos (para la validación Rule::in).
     *
     * @return array<int, string>
     */
    public static function codigos(): array
    {
        return array_keys(self::LISTA);
    }

    /**
     * Nombre del país para mostrar en tablas y reportes.
     * Si el valor guardado no es un código conocido (datos antiguos escritos
     * a mano, por ejemplo "Afganistán"), se muestra tal cual; vacío => '—'.
     */
    public static function nombre(?string $codigo): string
    {
        $codigo = trim((string) $codigo);

        if ($codigo === '') {
            return '—';
        }

        return self::LISTA[strtoupper($codigo)] ?? $codigo;
    }

    /**
     * Convierte lo guardado en la base a un código válido para el formulario:
     * acepta el código ('cl' o 'CL') o el nombre ('Chile'). Si no lo reconoce,
     * devuelve '' para que el usuario elija un país de la lista.
     */
    public static function normalizar(?string $valor): string
    {
        $valor = trim((string) $valor);

        if ($valor === '') {
            return '';
        }

        if (isset(self::LISTA[strtoupper($valor)])) {
            return strtoupper($valor);
        }

        $codigo = array_search(mb_strtolower($valor), array_map('mb_strtolower', self::LISTA), true);

        return $codigo === false ? '' : (string) $codigo;
    }
}
