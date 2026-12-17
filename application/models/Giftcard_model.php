<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Modelo para la gestión de Gift Cards y su estado de cuenta (movimientos).
 * Sigue los estándares PSR-12.
 */
class Giftcard_model extends CI_Model
{
    /**
     * Alfabeto limpio de 31 caracteres sin ambigüedades (excluye 0, O, 1, I, L).
     * 31^8 = 852,891,037,441 combinaciones posibles.
     */
    private const CLEAN_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct()
    {
        parent::__construct();
        $this->load->database();
        $this->ensureTables();
    }

    /**
     * Crea automáticamente las tablas requeridas si aún no existen en la base de datos.
     */
    public function ensureTables(): void
    {
        if (!$this->db->table_exists('gift_cards')) {
            $this->db->query("
                CREATE TABLE IF NOT EXISTS `gift_cards` (
                    `id` INT(11) NOT NULL AUTO_INCREMENT,
                    `codigo` VARCHAR(20) NOT NULL,
                    `fecha_creacion` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `usuario_creacion` INT(11) NOT NULL,
                    `cliente_id` INT(11) NULL DEFAULT NULL,
                    `saldo_actual` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `estado` ENUM('Inactiva', 'Activa', 'Anulada') NOT NULL DEFAULT 'Inactiva',
                    `fecha_activacion` DATETIME NULL DEFAULT NULL,
                    `observaciones` VARCHAR(255) NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_gift_cards_codigo` (`codigo`),
                    KEY `idx_gift_cards_estado` (`estado`),
                    KEY `idx_gift_cards_usuario` (`usuario_creacion`),
                    KEY `idx_gift_cards_cliente` (`cliente_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;
            ");
        }

        if (!$this->db->table_exists('gift_card_movimientos')) {
            $this->db->query("
                CREATE TABLE IF NOT EXISTS `gift_card_movimientos` (
                    `id` INT(11) NOT NULL AUTO_INCREMENT,
                    `gift_card_id` INT(11) NOT NULL,
                    `cliente_id` INT(11) NULL DEFAULT NULL,
                    `tipo_movimiento` ENUM('INGRESO', 'EGRESO') NOT NULL,
                    `monto` DECIMAL(12,2) NOT NULL,
                    `saldo_anterior` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `saldo_posterior` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `venta_id` INT(11) NULL DEFAULT NULL,
                    `nro_factura` VARCHAR(60) NULL DEFAULT NULL,
                    `usuario_id` INT(11) NOT NULL,
                    `observaciones` VARCHAR(255) NULL DEFAULT NULL,
                    `fecha_movimiento` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_gc_mov_card` (`gift_card_id`),
                    KEY `idx_gc_mov_cliente` (`cliente_id`),
                    KEY `idx_gc_mov_venta` (`venta_id`),
                    KEY `idx_gc_mov_fecha` (`fecha_movimiento`),
                    CONSTRAINT `fk_gc_mov_gift_card`
                        FOREIGN KEY (`gift_card_id`) REFERENCES `gift_cards` (`id`)
                        ON DELETE RESTRICT ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;
            ");
        }
    }

    /**
     * Genera un código criptográficamente seguro con formato GC-XXXX-XXXX.
     *
     * @return string
     */
    private function generateSecureCode(): string
    {
        $alphabet = self::CLEAN_ALPHABET;
        $alphabetLength = strlen($alphabet); // 31 caracteres
        // Límite para evitar sesgo de módulo (256 - (256 % 31) = 248)
        $maxValidByte = 256 - (256 % $alphabetLength);
        $chars = '';

        while (strlen($chars) < 8) {
            $bytes = random_bytes(16);
            $byteLen = strlen($bytes);
            for ($i = 0; $i < $byteLen && strlen($chars) < 8; $i++) {
                $val = ord($bytes[$i]);
                if ($val < $maxValidByte) {
                    $chars .= $alphabet[$val % $alphabetLength];
                }
            }
        }

        return 'GC-' . substr($chars, 0, 4) . '-' . substr($chars, 4, 4);
    }

    /**
     * Genera un lote de Gift Cards con códigos únicos verificados contra MySQL.
     * Todas nacen con saldo_actual = 0.00 y estado = 'Inactiva'.
     *
     * @param int         $quantity Cantidad de tarjetas a generar (1 a 1000)
     * @param int         $userId   ID del usuario que genera el lote
     * @param string|null $notes    Observación opcional del lote
     * @return array Lista de tarjetas creadas lista para exportar a Excel/CSV
     */
    public function generar_lote_giftcards(int $quantity = 50, int $userId = 1, ?string $notes = null): array
    {
        if ($quantity < 1 || $quantity > 1000) {
            throw new InvalidArgumentException('La cantidad debe estar entre 1 y 1000 tarjetas por lote.');
        }

        $uniqueCodes = [];
        $maxAttempts = 20;
        $attempt = 0;

        // Generar y validar contra la base de datos que ningún código exista previamente
        while (count($uniqueCodes) < $quantity && $attempt < $maxAttempts) {
            $attempt++;
            $needed = $quantity - count($uniqueCodes);
            $candidates = [];

            while (count($candidates) < $needed) {
                $code = $this->generateSecureCode();
                if (!isset($uniqueCodes[$code])) {
                    $candidates[$code] = $code;
                }
            }

            $candidateList = array_values($candidates);
            $existingRows = $this->db
                ->select('codigo')
                ->from('gift_cards')
                ->where_in('codigo', $candidateList)
                ->get()
                ->result_array();

            $existingMap = [];
            foreach ($existingRows as $row) {
                $existingMap[$row['codigo']] = true;
            }

            foreach ($candidateList as $code) {
                if (!isset($existingMap[$code])) {
                    $uniqueCodes[$code] = $code;
                }
            }
        }

        if (count($uniqueCodes) < $quantity) {
            throw new RuntimeException('No se pudieron generar todos los códigos únicos solicitados.');
        }

        $now = date('Y-m-d H:i:s');
        $cleanNotes = $notes !== null && trim($notes) !== '' ? substr(trim($notes), 0, 255) : null;
        $batchData = [];

        foreach ($uniqueCodes as $code) {
            $batchData[] = [
                'codigo' => $code,
                'fecha_creacion' => $now,
                'usuario_creacion' => $userId,
                'cliente_id' => null,
                'saldo_actual' => 0.00,
                'estado' => 'Inactiva',
                'fecha_activacion' => null,
                'observaciones' => $cleanNotes,
            ];
        }

        $this->db->trans_start();
        $this->db->insert_batch('gift_cards', $batchData);
        $this->db->trans_complete();

        if ($this->db->trans_status() === false) {
            throw new RuntimeException('Error al insertar el lote de Gift Cards en la base de datos.');
        }

        // Retornar los registros recién insertados con sus IDs reales
        return $this->db
            ->select('gc.id, gc.codigo, gc.fecha_creacion, gc.usuario_creacion, gc.saldo_actual, gc.estado, gc.observaciones, v.nombre AS usuario_nombre')
            ->from('gift_cards gc')
            ->join('vendedores v', 'gc.usuario_creacion = v.id', 'left')
            ->where_in('gc.codigo', array_values($uniqueCodes))
            ->order_by('gc.id', 'ASC')
            ->get()
            ->result_array();
    }

    /**
     * Obtiene el listado paginado y filtrado de Gift Cards junto con métricas resumen.
     *
     * @param array $filters Filtros (q, estado, page, limit)
     * @return array
     */
    public function getGiftcards(array $filters = []): array
    {
        $search = isset($filters['q']) ? trim((string) $filters['q']) : '';
        $status = isset($filters['estado']) ? trim((string) $filters['estado']) : '';
        $page = isset($filters['page']) ? max(1, intval($filters['page'])) : 1;
        $limit = isset($filters['limit']) ? max(1, min(1000, intval($filters['limit']))) : 25;

        $this->db->from('gift_cards gc');
        $this->db->join('vendedores v', 'gc.usuario_creacion = v.id', 'left');
        $this->db->join('clientes c', 'gc.cliente_id = c.id', 'left');

        if ($search !== '') {
            $escaped = $this->db->escape_like_str($search);
            $this->db->group_start();
            $this->db->like('gc.codigo', $escaped, 'both', false);
            $this->db->or_like('v.nombre', $escaped, 'both', false);
            $this->db->or_like('c.nombre', $escaped, 'both', false);
            $this->db->or_like('gc.observaciones', $escaped, 'both', false);
            $this->db->group_end();
        }

        if ($status !== '' && in_array($status, ['Inactiva', 'Activa', 'Anulada'], true)) {
            $this->db->where('gc.estado', $status);
        }

        $countDb = clone $this->db;
        $totalRecords = $countDb->count_all_results();

        $this->db->select('
            gc.id,
            gc.codigo,
            gc.fecha_creacion,
            gc.usuario_creacion,
            gc.cliente_id,
            gc.saldo_actual,
            gc.estado,
            gc.fecha_activacion,
            gc.observaciones,
            COALESCE(v.nombre, CONCAT("Usuario #", gc.usuario_creacion)) AS usuario_nombre,
            c.nombre AS cliente_nombre,
            c.nit AS cliente_nit,
            (SELECT COUNT(*) FROM gift_card_movimientos m WHERE m.gift_card_id = gc.id) AS total_movimientos
        ', false);
        $this->db->order_by('gc.id', 'DESC');
        $offset = ($page - 1) * $limit;
        $this->db->limit($limit, $offset);

        $rows = $this->db->get()->result_array();

        // Calcular métricas globales
        $statsRow = $this->db->query("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN estado = 'Inactiva' THEN 1 ELSE 0 END) AS inactivas,
                SUM(CASE WHEN estado = 'Activa' THEN 1 ELSE 0 END) AS activas,
                SUM(CASE WHEN estado = 'Anulada' THEN 1 ELSE 0 END) AS anuladas,
                COALESCE(SUM(CASE WHEN estado = 'Activa' THEN saldo_actual ELSE 0 END), 0) AS saldo_circulante
            FROM gift_cards
        ")->row_array();

        return [
            'data' => $rows,
            'total' => $totalRecords,
            'page' => $page,
            'pages' => (int) ceil($totalRecords / $limit),
            'limit' => $limit,
            'stats' => [
                'total' => intval($statsRow['total'] ?? 0),
                'inactivas' => intval($statsRow['inactivas'] ?? 0),
                'activas' => intval($statsRow['activas'] ?? 0),
                'anuladas' => intval($statsRow['anuladas'] ?? 0),
                'saldo_circulante' => floatval($statsRow['saldo_circulante'] ?? 0),
            ],
        ];
    }

    /**
     * Obtiene una Gift Card por su ID con información de usuario y cliente.
     *
     * @param int $giftCardId
     * @return array|null
     */
    public function getById(int $giftCardId): ?array
    {
        $row = $this->db
            ->select('
                gc.*,
                COALESCE(v.nombre, CONCAT("Usuario #", gc.usuario_creacion)) AS usuario_nombre,
                c.nombre AS cliente_nombre,
                c.nit AS cliente_nit
            ', false)
            ->from('gift_cards gc')
            ->join('vendedores v', 'gc.usuario_creacion = v.id', 'left')
            ->join('clientes c', 'gc.cliente_id = c.id', 'left')
            ->where('gc.id', $giftCardId)
            ->get()
            ->row_array();

        return $row ?: null;
    }

    /**
     * Obtiene el estado de cuenta (historial de ingresos y egresos) de una Gift Card.
     *
     * @param int $giftCardId
     * @return array
     */
    public function getMovementsByCard(int $giftCardId): array
    {
        return $this->db
            ->select('
                m.id,
                m.gift_card_id,
                m.cliente_id,
                m.tipo_movimiento,
                m.monto,
                m.saldo_anterior,
                m.saldo_posterior,
                m.venta_id,
                m.nro_factura,
                m.usuario_id,
                m.observaciones,
                m.fecha_movimiento,
                c.nombre AS cliente_nombre,
                c.nit AS cliente_nit,
                COALESCE(v.nombre, CONCAT("Usuario #", m.usuario_id)) AS usuario_nombre,
                vt.idventa AS venta_codigo,
                vt.total AS venta_total
            ', false)
            ->from('gift_card_movimientos m')
            ->join('clientes c', 'm.cliente_id = c.id', 'left')
            ->join('vendedores v', 'm.usuario_id = v.id', 'left')
            ->join('ventas vt', 'm.venta_id = vt.id', 'left')
            ->where('m.gift_card_id', $giftCardId)
            ->order_by('m.id', 'DESC')
            ->get()
            ->result_array();
    }

    /**
     * Registra un movimiento de INGRESO (carga/recarga) o EGRESO (pago de factura)
     * con bloqueo transaccional para garantizar integridad del saldo.
     *
     * @param array $payload
     * @return array
     */
    public function registerMovement(array $payload): array
    {
        $giftCardId = intval($payload['gift_card_id'] ?? 0);
        $movementType = strtoupper(trim((string) ($payload['tipo_movimiento'] ?? '')));
        $amount = round(floatval($payload['monto'] ?? 0), 2);
        $clientId = !empty($payload['cliente_id']) ? intval($payload['cliente_id']) : null;
        $saleId = !empty($payload['venta_id']) ? intval($payload['venta_id']) : null;
        $invoiceNumber = isset($payload['nro_factura']) && trim((string) $payload['nro_factura']) !== ''
            ? substr(trim((string) $payload['nro_factura']), 0, 60)
            : null;
        $userId = intval($payload['usuario_id'] ?? 1);
        $notes = isset($payload['observaciones']) && trim((string) $payload['observaciones']) !== ''
            ? substr(trim((string) $payload['observaciones']), 0, 255)
            : null;

        if ($giftCardId <= 0) {
            throw new InvalidArgumentException('Debe seleccionar una Gift Card válida.');
        }

        if (!in_array($movementType, ['INGRESO', 'EGRESO'], true)) {
            throw new InvalidArgumentException('El tipo de movimiento debe ser INGRESO o EGRESO.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('El monto del movimiento debe ser mayor a 0.');
        }

        $this->db->trans_begin();

        // Bloquear la fila de la tarjeta para evitar condiciones de carrera en el saldo
        $card = $this->db->query(
            'SELECT * FROM gift_cards WHERE id = ? FOR UPDATE',
            [$giftCardId]
        )->row_array();

        if (!$card) {
            $this->db->trans_rollback();
            throw new RuntimeException('Gift Card no encontrada.');
        }

        if ($card['estado'] === 'Anulada') {
            $this->db->trans_rollback();
            throw new InvalidArgumentException('No se pueden registrar movimientos en una Gift Card anulada.');
        }

        $previousBalance = round(floatval($card['saldo_actual']), 2);

        if ($movementType === 'EGRESO') {
            if ($card['estado'] !== 'Activa') {
                $this->db->trans_rollback();
                throw new InvalidArgumentException('La Gift Card está inactiva. Debe realizar una carga inicial antes de usarla.');
            }
            if ($previousBalance < $amount) {
                $this->db->trans_rollback();
                throw new InvalidArgumentException(
                    'Saldo insuficiente en la Gift Card. Saldo disponible: Bs ' . number_format($previousBalance, 2)
                );
            }
            $newBalance = round($previousBalance - $amount, 2);
        } else {
            $newBalance = round($previousBalance + $amount, 2);
        }

        // Si se proporcionó venta_id sin nro_factura, completar referencia desde la tabla ventas
        if ($saleId !== null && $invoiceNumber === null) {
            $saleRow = $this->db->select('id, idventa')->where('id', $saleId)->get('ventas')->row_array();
            if ($saleRow) {
                $invoiceNumber = !empty($saleRow['idventa']) ? (string) $saleRow['idventa'] : 'VTA-' . $saleRow['id'];
            }
        }

        $effectiveClientId = $clientId ?: (!empty($card['cliente_id']) ? intval($card['cliente_id']) : null);

        // Actualizar saldo y activar automáticamente si era carga inicial sobre tarjeta Inactiva
        $updateCard = [
            'saldo_actual' => $newBalance,
        ];

        if ($movementType === 'INGRESO' && $card['estado'] === 'Inactiva') {
            $updateCard['estado'] = 'Activa';
            $updateCard['fecha_activacion'] = date('Y-m-d H:i:s');
        }

        if ($effectiveClientId !== null && empty($card['cliente_id'])) {
            $updateCard['cliente_id'] = $effectiveClientId;
        }

        $this->db->where('id', $giftCardId)->update('gift_cards', $updateCard);

        // Insertar movimiento en el estado de cuenta
        $movementRecord = [
            'gift_card_id' => $giftCardId,
            'cliente_id' => $effectiveClientId,
            'tipo_movimiento' => $movementType,
            'monto' => $amount,
            'saldo_anterior' => $previousBalance,
            'saldo_posterior' => $newBalance,
            'venta_id' => $saleId,
            'nro_factura' => $invoiceNumber,
            'usuario_id' => $userId,
            'observaciones' => $notes,
            'fecha_movimiento' => date('Y-m-d H:i:s'),
        ];

        $this->db->insert('gift_card_movimientos', $movementRecord);
        $movementId = $this->db->insert_id();

        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            throw new RuntimeException('Error al registrar el movimiento en la base de datos.');
        }

        $this->db->trans_commit();

        return [
            'movement_id' => $movementId,
            'card' => $this->getById($giftCardId),
            'movements' => $this->getMovementsByCard($giftCardId),
        ];
    }

    /**
     * Obtiene una Gift Card por su código único (GC-XXXX-XXXX).
     *
     * @param string $code
     * @return array|null
     */
    public function getByCode(string $code): ?array
    {
        $cleanCode = strtoupper(trim($code));
        if ($cleanCode === '') {
            return null;
        }

        $row = $this->db
            ->select('
                gc.*,
                COALESCE(v.nombre, CONCAT("Usuario #", gc.usuario_creacion)) AS usuario_nombre,
                c.nombre AS cliente_nombre,
                c.nit AS cliente_nit,
                c.telefono AS cliente_telefono
            ', false)
            ->from('gift_cards gc')
            ->join('vendedores v', 'gc.usuario_creacion = v.id', 'left')
            ->join('clientes c', 'gc.cliente_id = c.id', 'left')
            ->where('gc.codigo', $cleanCode)
            ->get()
            ->row_array();

        return $row ?: null;
    }

    /**
     * Procesa una recarga de Gift Card como una venta en caja (tabla ventas + detalleventas)
     * e impacta simultáneamente gift_cards y gift_card_movimientos dentro de la misma transacción.
     * De este modo se suma automáticamente al cierre de caja por método de pago sin tocar stock físico.
     *
     * @param array $payload
     * @return array Datos completos para emitir el recibo PDF
     */
    public function processRechargeSale(array $payload): array
    {
        $giftCardId = intval($payload['gift_card_id'] ?? 0);
        $code = strtoupper(trim((string) ($payload['codigo'] ?? '')));
        $amount = round(floatval($payload['monto'] ?? 0), 2);
        $paymentMethod = trim((string) ($payload['formapago'] ?? 'efectivo'));
        $mixedPayment = isset($payload['pagomixto']) && trim((string) $payload['pagomixto']) !== ''
            ? trim((string) $payload['pagomixto'])
            : null;
        $amountPaid = isset($payload['pago']) ? round(floatval($payload['pago']), 2) : $amount;
        $userId = intval($payload['usuario_id'] ?? 1);
        $requestedSellerId = isset($payload['vendedor_id']) ? intval($payload['vendedor_id']) : 0;
        $sellerId = $requestedSellerId > 0 ? $requestedSellerId : $userId;
        $branchId = !empty($payload['idneg']) ? intval($payload['idneg']) : 1;

        // Validar que el vendedor seleccionado exista y esté activo
        if ($requestedSellerId > 0) {
            $activeSeller = $this->db
                ->select('id, nombre')
                ->from('vendedores')
                ->where('id', $requestedSellerId)
                ->where('LOWER(TRIM(estado))', 'activo')
                ->limit(1)
                ->get()
                ->row_array();

            if (!$activeSeller) {
                throw new InvalidArgumentException('El vendedor seleccionado no es válido o se encuentra inactivo.');
            }
        }

        $clientId = !empty($payload['idcliente']) ? intval($payload['idcliente']) : 0;
        $clientName = trim((string) ($payload['cliente'] ?? ''));
        $clientNit = trim((string) ($payload['nit'] ?? ''));
        $clientPhone = trim((string) ($payload['telefono'] ?? ''));
        $notes = trim((string) ($payload['comentario'] ?? ''));
        $qrAlias = isset($payload['qr_alias']) ? trim((string) $payload['qr_alias']) : '';

        if ($amount <= 0) {
            throw new InvalidArgumentException('El monto de recarga debe ser mayor a 0.');
        }

        if ($giftCardId <= 0 && $code === '') {
            throw new InvalidArgumentException('Debe seleccionar o escanear una Gift Card válida.');
        }

        if ($clientName === '') {
            throw new InvalidArgumentException('El nombre del cliente es obligatorio.');
        }

        $this->db->trans_begin();

        // Bloquear la tarjeta para evitar condiciones de carrera en el saldo
        if ($giftCardId > 0) {
            $card = $this->db->query(
                'SELECT * FROM gift_cards WHERE id = ? FOR UPDATE',
                [$giftCardId]
            )->row_array();
        } else {
            $card = $this->db->query(
                'SELECT * FROM gift_cards WHERE codigo = ? FOR UPDATE',
                [$code]
            )->row_array();
        }

        if (!$card) {
            $this->db->trans_rollback();
            throw new RuntimeException('Gift Card no encontrada en el sistema.');
        }

        if ($card['estado'] === 'Anulada') {
            $this->db->trans_rollback();
            throw new InvalidArgumentException('No se puede recargar una Gift Card en estado Anulada.');
        }

        $giftCardId = intval($card['id']);
        $cardCode = (string) $card['codigo'];

        // Crear el cliente automáticamente si no existía y se enviaron sus datos
        if ($clientId <= 0 && strtolower($clientName) !== 'cliente general' && strtolower($clientName) !== 'sin nombre') {
            if ($clientNit !== '') {
                $existingClient = $this->db->where('nit', $clientNit)->get('clientes')->row_array();
                if ($existingClient) {
                    $clientId = intval($existingClient['id']);
                }
            }
            if ($clientId <= 0) {
                $this->db->insert('clientes', [
                    'nombre' => substr($clientName, 0, 150),
                    'nit' => substr($clientNit, 0, 40),
                    'telefono' => substr($clientPhone, 0, 40),
                    'tipo_cliente' => 'Final',
                ]);
                $clientId = intval($this->db->insert_id());
            }
        }

        $now = date('Y-m-d H:i:s');
        $previousBalance = round(floatval($card['saldo_actual']), 2);
        $newBalance = round($previousBalance + $amount, 2);
        $change = max(0.0, round($amountPaid - $amount, 2));

        // 1. Registrar en tabla ventas para que sume automáticamente al Cierre de Caja por método de pago
        $idventa = uniqid('gc_');
        $saleComment = trim('[RECARGA_GIFTCARD:' . $cardCode . '] ' . $notes);

        $this->db->insert('ventas', [
            'idneg' => (string) $branchId,
            'idventa' => $idventa,
            'total' => $amount,
            'cliente' => substr($clientName, 0, 150),
            'telefono' => substr($clientPhone, 0, 50),
            'nit' => substr($clientNit, 0, 50),
            'formapago' => $paymentMethod,
            'fecha' => $now,
            'vendedor' => $sellerId,
            'idusr' => $userId,
            'con_factura' => 0,
            'porcentaje_aplicado' => 0,
            'idcliente' => $clientId,
            'pago' => $amountPaid,
            'saldo' => $change,
            'pagomixto' => $mixedPayment,
            'comentario' => substr($saleComment, 0, 255),
        ]);
        $saleRowId = intval($this->db->insert_id());

        // Vincular transacción bancaria QR BISA con la venta de recarga si corresponde
        if ($qrAlias !== '' && $this->db->table_exists('bisa_qr_transacciones')) {
            $this->db->where('alias', $qrAlias)->update('bisa_qr_transacciones', [
                'id_venta' => $idventa,
            ]);
        }

        // 2. Registrar línea descriptiva en detalleventas sin descontar inventario físico
        $this->db->insert('detalleventas', [
            'idventa' => $idventa,
            'idprod' => 'GIFTCARD',
            'inventario_id' => 0,
            'preciolocal' => 0,
            'precioventa' => $amount,
            'preciofinal' => $amount,
            'cuantos' => 1,
            'comision' => 0,
            'descripcion' => 'RECARGA GIFTCARD ' . $cardCode,
            'vendedor' => $sellerId,
            'pagocomision' => null,
            'observaciones' => $notes,
            'cierre' => null,
        ]);

        // 3. Actualizar saldo y activar automáticamente la Gift Card si estaba Inactiva
        $updateCard = [
            'saldo_actual' => $newBalance,
        ];
        if ($card['estado'] === 'Inactiva') {
            $updateCard['estado'] = 'Activa';
            $updateCard['fecha_activacion'] = $now;
        }
        if ($clientId > 0) {
            $updateCard['cliente_id'] = $clientId;
        }
        $this->db->where('id', $giftCardId)->update('gift_cards', $updateCard);

        // 4. Registrar el ingreso en gift_card_movimientos vinculado al recibo de venta
        $receiptNumber = 'REC-' . $saleRowId;
        $this->db->insert('gift_card_movimientos', [
            'gift_card_id' => $giftCardId,
            'cliente_id' => $clientId > 0 ? $clientId : null,
            'tipo_movimiento' => 'INGRESO',
            'monto' => $amount,
            'saldo_anterior' => $previousBalance,
            'saldo_posterior' => $newBalance,
            'venta_id' => $saleRowId,
            'nro_factura' => $receiptNumber,
            'usuario_id' => $userId,
            'observaciones' => substr('Recarga en caja (' . strtoupper($paymentMethod) . ')' . ($notes !== '' ? ' - ' . $notes : ''), 0, 255),
            'fecha_movimiento' => $now,
        ]);

        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            throw new RuntimeException('Error al procesar la recarga de la Gift Card en la base de datos.');
        }

        $this->db->trans_commit();

        // Obtener nombres de cajero, vendedor y sucursal para el recibo PDF
        $cashierRow = $this->db->select('nombre')->where('id', $userId)->get('vendedores')->row_array();
        $sellerRow = $sellerId === $userId
            ? $cashierRow
            : $this->db->select('nombre')->where('id', $sellerId)->get('vendedores')->row_array();
        $branchRow = $this->db->select('nombre, direccion, telefonos')->where('id', $branchId)->get('depositos')->row_array();

        return [
            'nro_venta' => $saleRowId,
            'nro_recibo' => $receiptNumber,
            'idventa' => $idventa,
            'fecha' => $now,
            'codigo' => $cardCode,
            'monto' => $amount,
            'saldo_anterior' => $previousBalance,
            'saldo_nuevo' => $newBalance,
            'formapago' => $paymentMethod,
            'pagomixto' => $mixedPayment,
            'pago' => $amountPaid,
            'cambio' => $change,
            'cliente' => [
                'id' => $clientId,
                'nombre' => $clientName,
                'nit' => $clientNit,
                'telefono' => $clientPhone,
            ],
            'vendedor_id' => $sellerId,
            'vendedor_nombre' => $sellerRow['nombre'] ?? ('Vendedor #' . $sellerId),
            'cajero_nombre' => $cashierRow['nombre'] ?? ('Usuario #' . $userId),
            'sucursal_nombre' => $branchRow['nombre'] ?? 'Sucursal Principal',
            'sucursal_direccion' => $branchRow['direccion'] ?? '',
            'sucursal_telefono' => $branchRow['telefonos'] ?? '',
            'card' => $this->getById($giftCardId),
        ];
    }

    /**
     * Obtiene las recargas recientes realizadas por un cajero en el día actual.
     *
     * @param int $userId
     * @return array
     */
    public function getTodayRecharges(int $userId): array
    {
        return $this->db
            ->select('
                m.id,
                m.gift_card_id,
                gc.codigo,
                m.monto,
                m.saldo_anterior,
                m.saldo_posterior,
                m.venta_id,
                m.nro_factura,
                m.fecha_movimiento,
                c.nombre AS cliente_nombre,
                c.nit AS cliente_nit,
                c.telefono AS cliente_telefono,
                vt.formapago,
                vt.pagomixto,
                vt.pago,
                vt.saldo AS cambio,
                vt.vendedor AS vendedor_id,
                COALESCE(ven.nombre, CONCAT("Vendedor #", vt.vendedor)) AS vendedor_nombre
            ', false)
            ->from('gift_card_movimientos m')
            ->join('gift_cards gc', 'm.gift_card_id = gc.id', 'inner')
            ->join('clientes c', 'm.cliente_id = c.id', 'left')
            ->join('ventas vt', 'm.venta_id = vt.id', 'left')
            ->join('vendedores ven', 'vt.vendedor = ven.id', 'left')
            ->where('m.tipo_movimiento', 'INGRESO')
            ->where('m.usuario_id', $userId)
            ->where('DATE(m.fecha_movimiento)', date('Y-m-d'))
            ->order_by('m.id', 'DESC')
            ->limit(30)
            ->get()
            ->result_array();
    }

    /**
     * Cambia el estado de una Gift Card (Inactiva, Activa, Anulada).
     *
     * @param int    $giftCardId
     * @param string $newStatus
     * @return array
     */
    public function updateStatus(int $giftCardId, string $newStatus): array
    {
        if (!in_array($newStatus, ['Inactiva', 'Activa', 'Anulada'], true)) {
            throw new InvalidArgumentException('Estado inválido. Valores permitidos: Inactiva, Activa, Anulada.');
        }

        $card = $this->getById($giftCardId);
        if (!$card) {
            throw new RuntimeException('Gift Card no encontrada.');
        }

        $updateData = ['estado' => $newStatus];
        if ($newStatus === 'Activa' && empty($card['fecha_activacion'])) {
            $updateData['fecha_activacion'] = date('Y-m-d H:i:s');
        }

        $this->db->where('id', $giftCardId)->update('gift_cards', $updateData);

        return $this->getById($giftCardId);
    }
}
