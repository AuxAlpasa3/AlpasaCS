<?php

declare(strict_types=1);

// ==========================================
// CONFIGURACION GENERAL
// ==========================================

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$origen = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origen === 'https://intranet.alpasamx.com') {

    header(
        'Access-Control-Allow-Origin: ' . $origen
    );

    header('Vary: Origin');

    header(
        'Access-Control-Allow-Methods: POST, OPTIONS'
    );

    header(
        'Access-Control-Allow-Headers: Content-Type, Authorization'
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {

    http_response_code(204);

    exit;
}


// ==========================================
// LIMITES DE FOTOGRAFIAS
// ==========================================

const CA_MAX_FOTO = 2097152;         // 2 MB

const CA_MAX_FOTOS = 12;

const CA_MAX_TOTAL_FOTOS = 10485760; // 10 MB

const CA_MAX_JSON = 15728640;        // 15 MB


// ==========================================
// CONTROL DE ERRORES HTTP
// ==========================================

class CAError extends RuntimeException
{
    public $status;

    public function __construct(
        int $status,
        string $message
    ) {
        parent::__construct($message);

        $this->status = $status;
    }
}


// ==========================================
// RESPUESTA JSON
// ==========================================

function caRespuesta(
    bool $success,
    string $message,
    $data = null,
    int $status = 200
): void {

    http_response_code($status);

    echo json_encode(
        [
            'success' => $success,
            'message' => $message,
            'data' => $data
        ],
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );
}


// ==========================================
// VALIDACION DE CAMPOS
// ==========================================

function caTexto(
    array $input,
    string $campo,
    int $maximo,
    bool $obligatorio = true
): ?string {

    $valor = $input[$campo] ?? null;

    if ($valor === null) {

        if ($obligatorio) {

            throw new CAError(
                400,
                "Campo requerido: {$campo}"
            );
        }

        return null;
    }

    if (!is_string($valor)) {

        throw new CAError(
            400,
            "Campo no válido: {$campo}"
        );
    }

    $valor = trim($valor);

    if ($valor === '') {

        if ($obligatorio) {

            throw new CAError(
                400,
                "Campo requerido: {$campo}"
            );
        }

        return null;
    }

    $longitud = function_exists('mb_strlen')
        ? mb_strlen($valor, 'UTF-8')
        : strlen($valor);

    if ($longitud > $maximo) {

        throw new CAError(
            400,
            "El campo {$campo} excede la longitud permitida."
        );
    }

    return $valor;
}


function caEntero(
    array $input,
    string $campo,
    bool $obligatorio = true
): ?int {

    $valor = $input[$campo] ?? null;

    if ($valor === null || $valor === '') {

        if ($obligatorio) {

            throw new CAError(
                400,
                "Campo requerido: {$campo}"
            );
        }

        return null;
    }

    if (
        !is_int($valor) &&
        !is_string($valor)
    ) {

        throw new CAError(
            400,
            "Identificador no válido: {$campo}"
        );
    }

    $resultado = filter_var(
        $valor,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 2147483647
            ]
        ]
    );

    if ($resultado === false) {

        throw new CAError(
            400,
            "Identificador no válido: {$campo}"
        );
    }

    return (int)$resultado;
}


function caIdAcceso(
    array $input
): string {

    $valor = $input['IdAcceso'] ?? null;

    if (
        !is_int($valor) &&
        !is_string($valor)
    ) {

        throw new CAError(
            400,
            'IdAcceso no válido.'
        );
    }

    $valor = (string)$valor;

    if (
        !preg_match(
            '/^[1-9][0-9]{0,18}$/',
            $valor
        )
    ) {

        throw new CAError(
            400,
            'IdAcceso no válido.'
        );
    }

    if (
        strlen($valor) === 19 &&
        strcmp(
            $valor,
            '9223372036854775807'
        ) > 0
    ) {

        throw new CAError(
            400,
            'IdAcceso fuera de rango.'
        );
    }

    return $valor;
}


function caEsLista(
    array $datos
): bool {

    if (count($datos) === 0) {

        return true;
    }

    return array_keys($datos) ===
        range(0, count($datos) - 1);
}


// ==========================================
// EJECUTAR CONSULTAS PDO
// ==========================================

function caConsultar(
    PDO $db,
    string $sql,
    array $parametros = []
): array {

    $stmt = $db->prepare($sql);

    foreach (
        $parametros as $nombre => $valor
    ) {

        if ($valor === null) {

            $tipo = PDO::PARAM_NULL;

        } elseif (is_int($valor)) {

            $tipo = PDO::PARAM_INT;

        } else {

            $tipo = PDO::PARAM_STR;
        }

        $stmt->bindValue(
            $nombre,
            $valor,
            $tipo
        );
    }

    $stmt->execute();

    $filas = [];

    do {

        if ($stmt->columnCount() > 0) {

            $filas = $stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            break;
        }

    } while ($stmt->nextRowset());

    $stmt->closeCursor();

    return $filas;
}


// ==========================================
// AUTENTICACION REAL DEL MODULO
// ==========================================

function caRequerirSesion(
    PDO $db
): array {

    $archivoAuth =
        __DIR__ .
        '/AutenticacionControlAcceso.php';

    if (!is_file($archivoAuth)) {

        throw new CAError(
            503,
            'La autenticación de Maniobras todavía no está configurada.'
        );
    }

    require_once $archivoAuth;

    if (!function_exists(
        'caIdentidadAutorizada'
    )) {

        throw new CAError(
            503,
            'La autenticación del módulo no está disponible.'
        );
    }

    /*
     * Esta funcion debera validar una
     * credencial de sesion real del servidor
     * y los permisos de Maniobras.
     *
     * No debe confiar en el IdUsuario
     * recibido desde el telefono.
     */

    $identidad =
        caIdentidadAutorizada($db);

    if (!is_array($identidad)) {

        throw new CAError(
            401,
            'Sesión no válida.'
        );
    }

    if (
        ($identidad['PuedeManiobras'] ?? false)
        !== true
    ) {

        throw new CAError(
            403,
            'El usuario no tiene permisos para Maniobras.'
        );
    }

    $idUsuario = caEntero(
        $identidad,
        'IdUsuario'
    );

    $idDispositivo = caTexto(
        $identidad,
        'IdDispositivo',
        100
    );

    // Validar la sesion activa en SQL Server.

    $sql = "

        DECLARE
            @Guardia NVARCHAR(100),
            @Ubicacion INT,
            @Dispositivo NVARCHAR(100);

        EXEC dbo.SP_CA_ContextoSesion

            @IdUsuario = :IdUsuario,

            @IdDispositivo = :IdDispositivo,

            @Guardia = @Guardia OUTPUT,

            @Ubicacion = @Ubicacion OUTPUT,

            @Dispositivo = @Dispositivo OUTPUT;

        SELECT

            @Guardia AS Guardia,

            @Ubicacion AS IdUbicacion,

            @Dispositivo AS Dispositivo;

    ";

    $filas = caConsultar(
        $db,
        $sql,
        [
            ':IdUsuario' => $idUsuario,

            ':IdDispositivo' =>
                $idDispositivo
        ]
    );

    if (empty($filas)) {

        throw new CAError(
            401,
            'Sesión del dispositivo no válida.'
        );
    }

    return [

        'IdUsuario' => $idUsuario,

        'IdDispositivo' => $idDispositivo,

        'Guardia' =>
            $filas[0]['Guardia'],

        'IdUbicacion' =>
            $filas[0]['IdUbicacion'],

        'Dispositivo' =>
            $filas[0]['Dispositivo']
    ];
}


// ==========================================
// OBTENER TIPOS DE VEHICULO
// ==========================================

function caObtenerTiposVehiculo(
    PDO $db
): array {

    return caConsultar(
        $db,
        'EXEC dbo.SP_CA_ObtenerTiposVehiculo'
    );
}


// ==========================================
// BUSCAR VEHICULOS DE MANIOBRAS
// ==========================================

function caBuscarVehiculos(
    PDO $db,
    array $input
): array {

    $busqueda = caTexto(
        $input,
        'Busqueda',
        100
    );

    return caConsultar(

        $db,

        'EXEC dbo.SP_CA_BuscarVehiculos
            @Busqueda = :Busqueda',

        [
            ':Busqueda' => $busqueda
        ]
    );
}


// ==========================================
// BUSCAR TRANSPORTISTAS
// ==========================================

function caBuscarTransportistas(
    PDO $db,
    array $input
): array {

    $busqueda = caTexto(
        $input,
        'Busqueda',
        150
    );

    return caConsultar(

        $db,

        'EXEC dbo.SP_CA_BuscarTransportistas
            @Busqueda = :Busqueda',

        [
            ':Busqueda' => $busqueda
        ]
    );
}


// ==========================================
// BUSCAR OPERADORES
// ==========================================

function caBuscarOperadores(
    PDO $db,
    array $input
): array {

    $busqueda = caTexto(
        $input,
        'Busqueda',
        150
    );

    $idTransportista = caEntero(
        $input,
        'IdTransportista',
        false
    );

    $idProveedorOrigen = caEntero(
        $input,
        'IdProveedorOrigen',
        false
    );

    return caConsultar(

        $db,

        'EXEC dbo.SP_CA_BuscarOperadores

            @Busqueda = :Busqueda,

            @IdTransportista =
                :IdTransportista,

            @IdProveedorOrigen =
                :IdProveedorOrigen',

        [

            ':Busqueda' => $busqueda,

            ':IdTransportista' =>
                $idTransportista,

            ':IdProveedorOrigen' =>
                $idProveedorOrigen
        ]
    );
}


// ==========================================
// VALIDAR CONFIGURACION Y CONDICION
// ==========================================

function caConfiguracion(
    array $input
): string {

    $valor = strtoupper(
        caTexto(
            $input,
            'Configuracion',
            15
        )
    );

    if (!in_array(
        $valor,
        [
            'PLANA',
            'CAJA_SECA',
            'CONTENEDOR'
        ],
        true
    )) {

        throw new CAError(
            400,
            'Configuración no válida.'
        );
    }

    return $valor;
}


function caCondicion(
    array $input
): string {

    $valor = strtoupper(
        caTexto(
            $input,
            'Condicion',
            10
        )
    );

    if (!in_array(
        $valor,
        [
            'VACIA',
            'CARGADA'
        ],
        true
    )) {

        throw new CAError(
            400,
            'Condición no válida.'
        );
    }

    return $valor;
}


// ==========================================
// OBTENER CHECKLIST
// ==========================================

function caObtenerChecklist(
    PDO $db,
    array $input
): array {

    return caConsultar(

        $db,

        'EXEC dbo.SP_CA_ObtenerChecklist

            @Configuracion =
                :Configuracion,

            @Condicion =
                :Condicion',

        [

            ':Configuracion' =>
                caConfiguracion($input),

            ':Condicion' =>
                caCondicion($input)
        ]
    );
}


// ==========================================
// DIRECTORIO DE FOTOGRAFIAS
// ==========================================

function caDirectorioEvidencias(): array {

    $base =
        getenv('CA_EVIDENCIAS_DIR');

    if (!$base) {

        $base =
            'C:\\ALPASAAPP_DATOS\\Maniobras\\Evidencias';
    }

    $baseReal = realpath($base);

    if (
        $baseReal === false ||
        !is_dir($baseReal) ||
        !is_writable($baseReal)
    ) {

        throw new CAError(
            500,
            'El almacenamiento de evidencias no está disponible.'
        );
    }

    // Evitar guardar dentro del directorio web.

    $documentRoot =
        $_SERVER['DOCUMENT_ROOT'] ?? '';

    $webReal = $documentRoot !== ''
        ? realpath($documentRoot)
        : false;

    $baseNormalizada = strtolower(
        rtrim(
            str_replace(
                '\\',
                '/',
                $baseReal
            ),
            '/'
        )
    );

    if ($webReal !== false) {

        $webNormalizado = strtolower(

            rtrim(
                str_replace(
                    '\\',
                    '/',
                    $webReal
                ),
                '/'
            )
        );

        if (

            $baseNormalizada ===
                $webNormalizado

            || strpos(

                $baseNormalizada . '/',

                $webNormalizado . '/'

            ) === 0

        ) {

            throw new CAError(
                500,
                'El almacenamiento de evidencias debe estar fuera del directorio web.'
            );
        }
    }

    $relativo = gmdate('Y/m');

    $directorio =
        $baseReal .
        DIRECTORY_SEPARATOR .
        str_replace(
            '/',
            DIRECTORY_SEPARATOR,
            $relativo
        );

    if (!is_dir($directorio)) {

        if (
            !mkdir($directorio, 0750, true)
            && !is_dir($directorio)
        ) {

            throw new CAError(
                500,
                'No fue posible preparar las evidencias.'
            );
        }
    }

    $real = realpath($directorio);

    if (
        $real === false ||
        !is_writable($real)
    ) {

        throw new CAError(
            500,
            'El directorio de evidencias no permite escritura.'
        );
    }

    $realNormalizado = strtolower(
        rtrim(
            str_replace('\\', '/', $real),
            '/'
        )
    );

    if (
        strpos(
            $realNormalizado . '/',
            $baseNormalizada . '/'
        ) !== 0
    ) {

        throw new CAError(
            500,
            'Directorio de evidencias no válido.'
        );
    }

    return [

        'Fisico' => $real,

        'Relativo' => $relativo
    ];
}


// ==========================================
// VALIDAR Y GUARDAR UNA FOTOGRAFIA
// ==========================================

function caGuardarFotografia(

    array $foto,

    array &$archivos,

    int &$totalBytes

): array {

    $base64 = $foto['FotoBase64'] ?? null;

    if (
        !is_string($base64) ||
        trim($base64) === ''
    ) {

        throw new CAError(
            400,
            'Fotografía no válida.'
        );
    }

    $base64 = preg_replace(

        '#^data:image/(jpeg|png);base64,#i',

        '',

        $base64

    );

    if (

        strlen($base64) >
            ceil(CA_MAX_FOTO * 4 / 3) + 4

    ) {

        throw new CAError(
            413,
            'La fotografía excede el límite de 2 MB.'
        );
    }

    $binario = base64_decode(
        $base64,
        true
    );

    if ($binario === false) {

        throw new CAError(
            400,
            'No fue posible decodificar la fotografía.'
        );
    }

    $bytes = strlen($binario);

    if (
        $bytes === 0 ||
        $bytes > CA_MAX_FOTO
    ) {

        throw new CAError(
            413,
            'Tamaño de fotografía no permitido.'
        );
    }

    $totalBytes += $bytes;

    if (
        $totalBytes > CA_MAX_TOTAL_FOTOS
    ) {

        throw new CAError(
            413,
            'Las evidencias exceden el tamaño total permitido.'
        );
    }

    $info = @getimagesizefromstring(
        $binario
    );

    if ($info === false) {

        throw new CAError(
            400,
            'El archivo recibido no es una imagen válida.'
        );
    }

    $mime = $info['mime'] ?? '';

    if (!in_array(
        $mime,
        [
            'image/jpeg',
            'image/png'
        ],
        true
    )) {

        throw new CAError(
            400,
            'Solo se permiten imágenes JPEG y PNG.'
        );
    }

    $ancho = (int)$info[0];

    $alto = (int)$info[1];

    if (

        $ancho <= 0 ||
        $alto <= 0 ||

        $ancho > 8192 ||
        $alto > 8192 ||

        ($ancho * $alto) > 20000000

    ) {

        throw new CAError(
            400,
            'Las dimensiones de la imagen no son válidas.'
        );
    }

    if (!function_exists(
        'imagecreatefromstring'
    )) {

        throw new CAError(
            500,
            'La extensión GD de PHP no está disponible.'
        );
    }

    $imagen = @imagecreatefromstring(
        $binario
    );

    unset($binario, $base64);

    if ($imagen === false) {

        throw new CAError(
            400,
            'No fue posible procesar la imagen.'
        );
    }

    $recurso = null;

    try {

        $directorio =
            caDirectorioEvidencias();

        // Nombre aleatorio generado
        // exclusivamente por el servidor.

        $nombre =

            'CA_' .

            gmdate('Ymd_His') .

            '_' .

            bin2hex(random_bytes(16)) .

            '.jpg';

        $rutaFisica =

            $directorio['Fisico'] .

            DIRECTORY_SEPARATOR .

            $nombre;

        $rutaRelativa =

            $directorio['Relativo'] .

            '/' .

            $nombre;


        // Crear sin sobrescribir archivos previos.

        $recurso = @fopen(
            $rutaFisica,
            'xb'
        );

        if ($recurso === false) {

            throw new CAError(
                500,
                'No fue posible crear la evidencia.'
            );
        }

        $archivos[] = [

            'Fisico' => $rutaFisica,

            'Relativo' => $rutaRelativa
        ];

        // Recodificar la imagen a JPEG.

        if (!imagejpeg(
            $imagen,
            $recurso,
            82
        )) {

            throw new CAError(
                500,
                'No fue posible guardar la evidencia.'
            );
        }

        fclose($recurso);

        $recurso = null;

        clearstatcache(
            true,
            $rutaFisica
        );

        if (

            !is_file($rutaFisica)

            || filesize($rutaFisica) <= 0

        ) {

            throw new CAError(
                500,
                'La evidencia no se guardó correctamente.'
            );
        }

        return [

            'NombreArchivo' => $nombre,

            'RutaFoto' => $rutaRelativa
        ];

    } finally {

        if (is_resource($recurso)) {

            fclose($recurso);
        }

        imagedestroy($imagen);
    }
}


// ==========================================
// ELIMINAR ARCHIVOS NO REGISTRADOS
// ==========================================

function caLimpiarArchivos(
    array $archivos
): void {

    foreach ($archivos as $archivo) {

        $ruta = $archivo['Fisico'] ?? '';

        if (
            $ruta !== '' &&
            is_file($ruta)
        ) {

            if (!@unlink($ruta)) {

                error_log(
                    'CA: evidencia pendiente de limpieza: ' .
                    $archivo['Relativo']
                );
            }
        }
    }
}


// ==========================================
// PREPARAR RESPUESTAS Y FOTOGRAFIAS
// ==========================================

function caPrepararChecklist(

    array $input,

    array &$archivos

): array {

    $checklist =
        $input['Checklist'] ?? null;

    if (

        !is_array($checklist)

        || !caEsLista($checklist)

        || count($checklist) === 0

        || count($checklist) > 100

    ) {

        throw new CAError(
            400,
            'Checklist no válido.'
        );
    }

    $resultado = [];

    $puntosProcesados = [];

    $totalFotos = 0;

    $totalBytes = 0;

    foreach ($checklist as $punto) {

        if (!is_array($punto)) {

            throw new CAError(
                400,
                'Punto de revisión no válido.'
            );
        }

        $idPunto = caEntero(
            $punto,
            'IdPunto'
        );

        if (isset(
            $puntosProcesados[$idPunto]
        )) {

            throw new CAError(
                400,
                'Hay puntos de inspección duplicados.'
            );
        }

        $puntosProcesados[$idPunto] = true;

        $respuesta = strtoupper(

            caTexto(
                $punto,
                'Respuesta',
                15
            )
        );

        if (!in_array(
            $respuesta,
            [
                'CUMPLE',
                'NO_CUMPLE',
                'NV'
            ],
            true
        )) {

            throw new CAError(
                400,
                'Respuesta del checklist no válida.'
            );
        }

        $observaciones = caTexto(

            $punto,

            'Observaciones',

            500,

            false
        );

        if (

            in_array(
                $respuesta,
                [
                    'NO_CUMPLE',
                    'NV'
                ],
                true
            )

            && $observaciones === null

        ) {

            throw new CAError(
                400,
                'Debe capturar las observaciones del hallazgo.'
            );
        }

        $fotos =
            $punto['Fotografias'] ?? [];

        if (
            !is_array($fotos) ||
            !caEsLista($fotos)
        ) {

            throw new CAError(
                400,
                'Las fotografías no son válidas.'
            );
        }

        if (

            $respuesta === 'NO_CUMPLE'

            && count($fotos) === 0

        ) {

            throw new CAError(
                400,
                'Cada incumplimiento requiere evidencia fotográfica.'
            );
        }

        $fotografiasGuardadas = [];

        foreach ($fotos as $foto) {

            if (!is_array($foto)) {

                throw new CAError(
                    400,
                    'Formato de fotografía no válido.'
                );
            }

            $totalFotos++;

            if ($totalFotos > CA_MAX_FOTOS) {

                throw new CAError(
                    413,
                    'Se excedió el máximo de fotografías por inspección.'
                );
            }

            $fotografiasGuardadas[] =
                caGuardarFotografia(
                    $foto,
                    $archivos,
                    $totalBytes
                );
        }

        $resultado[] = [

            'IdPunto' => $idPunto,

            'Respuesta' => $respuesta,

            'Observaciones' =>
                $observaciones,

            'Fotografias' =>
                $fotografiasGuardadas
        ];
    }

    return $resultado;
}


// ==========================================
// REGISTRAR ENTRADA
// ==========================================

function caRegistrarEntrada(

    PDO $db,

    array $input,

    array $sesion,

    array &$archivos,

    bool &$registroIniciado

): array {

    if (
        ($input['InspeccionConfirmada'] ?? null)
        !== true
    ) {

        throw new CAError(
            400,
            'Confirme la inspección física.'
        );
    }

    $idTipo = caEntero(
        $input,
        'IdTipoVehiculo'
    );

    $placas = strtoupper(

        caTexto(
            $input,
            'Placas',
            50
        )
    );

    $idTransportista = caEntero(

        $input,

        'IdTransportista',

        false
    );

    $idProveedorOrigen = caEntero(

        $input,

        'IdProveedorOrigen',

        false
    );

    $idOperador = caEntero(

        $input,

        'IdOperador',

        false
    );

    $origenOperador = caTexto(

        $input,

        'OrigenOperador',

        30,

        false
    );

    $idOperadorOrigen = caEntero(

        $input,

        'IdOperadorOrigen',

        false
    );

    $transportista = caTexto(

        $input,

        'Transportista',

        150,

        $idTransportista === null &&

        $idProveedorOrigen === null
    );

    $operadorExistente =

        $idOperador !== null ||

        (
            $idOperadorOrigen !== null &&

            in_array(
                $origenOperador,
                [
                    'EMPLEADO_PROVEEDOR',
                    'PROVEEDOR_PERSONAL'
                ],
                true
            )
        );

    $operador = caTexto(

        $input,

        'Operador',

        150,

        !$operadorExistente
    );

    $configuracion =
        caConfiguracion($input);

    $condicion =
        caCondicion($input);


    // Obtener checklist real del servidor.

    $esperados = caObtenerChecklist(

        $db,

        [

            'Configuracion' =>
                $configuracion,

            'Condicion' =>
                $condicion
        ]
    );

    $recibidos =
        $input['Checklist'] ?? null;

    if (!is_array($recibidos)) {

        throw new CAError(
            400,
            'Checklist no válido.'
        );
    }

    $idsEsperados = array_map(

        'intval',

        array_column(
            $esperados,
            'IdPunto'
        )
    );

    $idsRecibidos = [];

    foreach ($recibidos as $punto) {

        if (!is_array($punto)) {

            throw new CAError(
                400,
                'Punto no válido.'
            );
        }

        $idsRecibidos[] =
            caEntero(
                $punto,
                'IdPunto'
            );
    }

    sort($idsEsperados);

    sort($idsRecibidos);

    if (

        count($idsEsperados) === 0 ||

        $idsEsperados !== $idsRecibidos

    ) {

        throw new CAError(
            400,
            'El checklist no corresponde a la unidad seleccionada.'
        );
    }


    // Validar y almacenar las evidencias.

    $checklist = caPrepararChecklist(

        $input,

        $archivos
    );

    $checklistJson = json_encode(

        $checklist,

        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    );


    // El procedimiento SQL controla
    // la transaccion completa.

    $sql = '

        EXEC dbo.SP_CA_RegistrarEntrada

            @IdUsuario = :IdUsuario,

            @IdDispositivo =
                :IdDispositivo,

            @IdTipoVehiculo =
                :IdTipoVehiculo,

            @Placas = :Placas,

            @Operador = :Operador,

            @Transportista =
                :Transportista,

            @Configuracion =
                :Configuracion,

            @Condicion =
                :Condicion,

            @InspeccionConfirmada = 1,

            @ChecklistJson =
                :ChecklistJson,

            @IdTransportista =
                :IdTransportista,

            @IdProveedorOrigen =
                :IdProveedorOrigen,

            @IdOperador =
                :IdOperador,

            @OrigenOperador =
                :OrigenOperador,

            @IdOperadorOrigen =
                :IdOperadorOrigen

    ';


    $registroIniciado = true;


    $filas = caConsultar(

        $db,

        $sql,

        [

            ':IdUsuario' =>
                $sesion['IdUsuario'],

            ':IdDispositivo' =>
                $sesion['IdDispositivo'],

            ':IdTipoVehiculo' =>
                $idTipo,

            ':Placas' =>
                $placas,

            ':Operador' =>
                $operador,

            ':Transportista' =>
                $transportista,

            ':Configuracion' =>
                $configuracion,

            ':Condicion' =>
                $condicion,

            ':ChecklistJson' =>
                $checklistJson,

            ':IdTransportista' =>
                $idTransportista,

            ':IdProveedorOrigen' =>
                $idProveedorOrigen,

            ':IdOperador' =>
                $idOperador,

            ':OrigenOperador' =>
                $origenOperador,

            ':IdOperadorOrigen' =>
                $idOperadorOrigen
        ]
    );

    if (empty($filas)) {

        throw new RuntimeException(
            'La base de datos no devolvió el folio de entrada.'
        );
    }

    return $filas[0];
}


// ==========================================
// BUSCAR ENTRADA ABIERTA
// ==========================================

function caBuscarEntradaAbierta(

    PDO $db,

    array $input

): array {

    $placas = caTexto(

        $input,

        'Placas',

        50
    );

    return caConsultar(

        $db,

        'EXEC dbo.SP_CA_BuscarEntradaAbierta
            @Placas = :Placas',

        [
            ':Placas' => $placas
        ]
    );
}


// ==========================================
// REGISTRAR SALIDA
// ==========================================

function caRegistrarSalida(

    PDO $db,

    array $input,

    array $sesion

): array {

    $idAcceso = caIdAcceso(
        $input
    );

    $filas = caConsultar(

        $db,

        'EXEC dbo.SP_CA_RegistrarSalida

            @IdAcceso = :IdAcceso,

            @IdUsuario = :IdUsuario,

            @IdDispositivo =
                :IdDispositivo',

        [

            ':IdAcceso' =>
                $idAcceso,

            ':IdUsuario' =>
                $sesion['IdUsuario'],

            ':IdDispositivo' =>
                $sesion['IdDispositivo']
        ]
    );

    if (empty($filas)) {

        throw new RuntimeException(
            'No se recibió la confirmación de salida.'
        );
    }

    return $filas[0];
}


// ==========================================
// MENSAJES CONTROLADOS DE SQL SERVER
// ==========================================

function caMensajeSql(
    int $codigo
): ?array {

    $mensajes = [

        51100 => 'Configuración no válida.',

        51101 => 'Condición no válida.',

        51102 => 'El usuario no está activo.',

        51103 => 'La sesión del dispositivo no está activa.',

        51104 => 'Ubicación del dispositivo no válida.',

        51105 => 'Confirme la inspección física.',

        51106 => 'Configuración no válida.',

        51107 => 'Condición no válida.',

        51108 => 'Placas no válidas.',

        51109 => 'Placas no válidas.',

        51110 => 'Checklist no válido.',

        51111 => 'Formato de respuestas no válido.',

        51112 => 'Verifique las respuestas y observaciones.',

        51113 => 'Existen puntos duplicados.',

        51114 => 'Formato de fotografías no válido.',

        51115 => 'Referencias de evidencias no válidas.',

        51116 => 'Fotografías duplicadas.',

        51117 => 'Todo incumplimiento requiere una fotografía.',

        51118 => 'Tipo de vehículo no disponible.',

        51119 => 'No existe un checklist habilitado.',

        51120 => 'El checklist cambió o está incompleto.',

        51121 => 'Transportista no disponible.',

        51122 => 'El transportista seleccionado no coincide.',

        51123 => 'Proveedor no disponible.',

        51124 => 'Nombre de transportista no válido.',

        51125 => 'El transportista está inactivo.',

        51126 => 'El proveedor tiene otra relación.',

        51127 => 'El operador no pertenece a la empresa seleccionada o está inactivo.',

        51128 => 'Origen del operador no válido.',

        51129 => 'Operador no válido.',

        51130 => 'El operador está inactivo.',

        51131 => 'El vehículo está inactivo.',

        51132 => 'El tipo de vehículo no coincide con las placas registradas.',

        51133 => 'El vehículo ya tiene una entrada abierta.',

        51134 => 'La salida ya fue registrada o no existe una entrada abierta.'
    ];

    if (!isset($mensajes[$codigo])) {

        return null;
    }

    $status = 400;

    if (in_array(
        $codigo,
        [51102, 51103, 51104],
        true
    )) {

        $status = 401;

    } elseif (in_array(
        $codigo,
        [51120, 51132, 51133, 51134],
        true
    )) {

        $status = 409;
    }

    return [

        'Status' => $status,

        'Mensaje' =>
            $mensajes[$codigo]
    ];
}


// ==========================================
// CONTROLADOR PRINCIPAL
// ==========================================

$Conexion = null;

$archivos = [];

$registroIniciado = false;

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        header('Allow: POST, OPTIONS');

        throw new CAError(
            405,
            'Método no permitido.'
        );
    }

    $longitud = (int)(
        $_SERVER['CONTENT_LENGTH'] ?? 0
    );

    if ($longitud > CA_MAX_JSON) {

        throw new CAError(
            413,
            'La solicitud excede el tamaño permitido.'
        );
    }

    $contenido = file_get_contents(

        'php://input',

        false,

        null,

        0,

        CA_MAX_JSON + 1
    );

    if ($contenido === false) {

        throw new CAError(
            400,
            'No fue posible leer la solicitud.'
        );
    }

    if (
        strlen($contenido) > CA_MAX_JSON
    ) {

        throw new CAError(
            413,
            'La solicitud es demasiado grande.'
        );
    }

    $input = json_decode(

        $contenido,

        true,

        64
    );

    unset($contenido);

    if (
        json_last_error() !== JSON_ERROR_NONE ||
        !is_array($input)
    ) {

        throw new CAError(
            400,
            'Datos JSON no válidos.'
        );
    }

    $accion = caTexto(

        $input,

        'Accion',

        50
    );


    // Conexion original de Alpasa.

    require_once
        __DIR__ .
        '/../../api/db/conexion.php';


    if (!($Conexion instanceof PDO)) {

        throw new RuntimeException(
            'Conexión PDO no disponible.'
        );
    }

    $Conexion->setAttribute(

        PDO::ATTR_ERRMODE,

        PDO::ERRMODE_EXCEPTION
    );


    // Validar autenticacion y permisos.

    $sesion = caRequerirSesion(
        $Conexion
    );


    // ======================================
    // OPERACIONES AUTORIZADAS
    // ======================================

    switch ($accion) {

        case 'obtenerTiposVehiculo':

            $datos =
                caObtenerTiposVehiculo(
                    $Conexion
                );

            caRespuesta(
                true,
                'Tipos de vehículos consultados.',
                $datos
            );

            break;


        case 'buscarVehiculos':

            $datos =
                caBuscarVehiculos(
                    $Conexion,
                    $input
                );

            caRespuesta(
                true,
                'Vehículos consultados.',
                $datos
            );

            break;


        case 'buscarTransportistas':

            $datos =
                caBuscarTransportistas(
                    $Conexion,
                    $input
                );

            caRespuesta(
                true,
                'Transportistas consultados.',
                $datos
            );

            break;


        case 'buscarOperadores':

            $datos =
                caBuscarOperadores(
                    $Conexion,
                    $input
                );

            caRespuesta(
                true,
                'Operadores consultados.',
                $datos
            );

            break;


        case 'obtenerChecklist':

            $datos =
                caObtenerChecklist(
                    $Conexion,
                    $input
                );

            caRespuesta(
                true,
                'Checklist consultado.',
                $datos
            );

            break;


        case 'registrarEntrada':

            $datos =
                caRegistrarEntrada(

                    $Conexion,

                    $input,

                    $sesion,

                    $archivos,

                    $registroIniciado
                );

            caRespuesta(

                true,

                'Entrada registrada correctamente.',

                $datos,

                201
            );

            break;


        case 'buscarEntradaAbierta':

            $datos =
                caBuscarEntradaAbierta(

                    $Conexion,

                    $input
                );

            caRespuesta(

                true,

                count($datos) > 0

                    ? 'Entrada encontrada.'

                    : 'No existe una entrada abierta.',

                $datos
            );

            break;


        case 'registrarSalida':

            $datos =
                caRegistrarSalida(

                    $Conexion,

                    $input,

                    $sesion
                );

            caRespuesta(

                true,

                'Salida registrada correctamente.',

                $datos
            );

            break;


        default:

            throw new CAError(

                400,

                'Acción no disponible.'
            );
    }


} catch (CAError $e) {

    // Limpiar solo antes de intentar registrar.

    if (!$registroIniciado) {

        caLimpiarArchivos($archivos);
    }

    caRespuesta(

        false,

        $e->getMessage(),

        null,

        $e->status
    );


} catch (PDOException $e) {

    $codigo = (int)(
        $e->errorInfo[1] ?? 0
    );

    $errorControlado =
        caMensajeSql($codigo);

    // Los errores controlados del procedimiento
    // garantizan el rechazo del registro.

    if (

        !$registroIniciado ||

        $errorControlado !== null

    ) {

        caLimpiarArchivos($archivos);

    } else {

        // Si el resultado es incierto,
        // conservar evidencias para conciliacion.

        foreach ($archivos as $archivo) {

            error_log(

                'CA: evidencia pendiente de conciliación: ' .

                $archivo['Relativo']
            );
        }
    }

    error_log(

        'CA SQL ERROR: ' .

        $e->getMessage()
    );


    if ($errorControlado !== null) {

        caRespuesta(

            false,

            $errorControlado['Mensaje'],

            null,

            $errorControlado['Status']
        );

    } else {

        caRespuesta(

            false,

            'No fue posible confirmar la operación. Consulte el registro antes de intentar nuevamente.',

            null,

            500
        );
    }


} catch (Throwable $e) {

    if (!$registroIniciado) {

        caLimpiarArchivos($archivos);

    } else {