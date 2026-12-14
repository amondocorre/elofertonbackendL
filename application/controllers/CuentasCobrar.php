<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Controlador de Cuentas por Cobrar.
 * Sigue los estándares PSR-12 y control de permisos mediante MY_Controller.
 */
class CuentasCobrar extends MY_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->database();
        $this->check_table();
    }

    /**
     * Asegura la existencia de la tabla de pagos de ventas y sus columnas extendidas.
     */
    private function check_table()
    {
        $sql = "CREATE TABLE IF NOT EXISTS pagos_ventas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            idventa VARCHAR(50) NOT NULL,
            monto DECIMAL(10,2) NOT NULL,
            fecha_pago DATETIME DEFAULT CURRENT_TIMESTAMP,
            metodo_pago VARCHAR(100),
            pagomixto VARCHAR(200) NULL,
            sucursal_id INT NULL,
            giftcard_codigo VARCHAR(20) NULL,
            usuario_id INT,
            comentario TEXT
        )";
        $this->db->query($sql);

        // Consultar columnas reales sin caché y proteger contra peticiones simultáneas
        $existingCols = [];
        $colsQuery = $this->db->query("SHOW COLUMNS FROM pagos_ventas");
        if ($colsQuery) {
            foreach ($colsQuery->result_array() as $col) {
                $existingCols[strtolower($col['Field'])] = true;
            }
        }

        $prevDebug = $this->db->db_debug;
        $this->db->db_debug = false;

        if (!isset($existingCols['pagomixto'])) {
            $this->db->query("ALTER TABLE pagos_ventas ADD COLUMN pagomixto VARCHAR(200) NULL AFTER metodo_pago");
        }
        if (!isset($existingCols['sucursal_id'])) {
            $this->db->query("ALTER TABLE pagos_ventas ADD COLUMN sucursal_id INT NULL AFTER pagomixto");
        }
        if (!isset($existingCols['giftcard_codigo'])) {
            $this->db->query("ALTER TABLE pagos_ventas ADD COLUMN giftcard_codigo VARCHAR(20) NULL AFTER sucursal_id");
        }
        if (!isset($existingCols['lote_pago'])) {
            $this->db->query("ALTER TABLE pagos_ventas ADD COLUMN lote_pago VARCHAR(50) NULL AFTER giftcard_codigo");
        }

        $this->db->db_debug = $prevDebug;
    }

    /**
     * Obtiene el rol y la sucursal activa desde las cabeceras HTTP.
     *
     * @return array
     */
    private function getRequestContext(): array
    {
        $rolId = $this->input->get_request_header('X-Rol-Id', true);
        if (empty($rolId)) {
            $rolId = $_SERVER['HTTP_X_ROL_ID'] ?? ($_SERVER['HTTP_X_Rol_Id'] ?? '');
        }
        $branchId = $this->input->get_request_header('X-Active-Branch', true);
        if (empty($branchId)) {
            $branchId = $_SERVER['HTTP_X_ACTIVE_BRANCH'] ?? ($_SERVER['HTTP_X_Active_Branch'] ?? '');
        }

        return [
            'rol_id' => intval($rolId),
            'branch_id' => intval($branchId),
        ];
    }

    /**
     * Valida que el usuario tenga permiso en Cuentas por Cobrar o en Ventas a Crédito.
     *
     * @param string $action Acción requerida (ver, crear, editar, eliminar)
     * @return string Nombre del módulo con permiso concedido
     */
    private function checkCreditPermission(string $action = 'ver'): string
    {
        $userId = $this->input->get_request_header('X-User-Id', true);
        if (empty($userId)) {
            $userId = $_SERVER['HTTP_X_USER_ID'] ?? ($_SERVER['HTTP_X_User_Id'] ?? '');
        }
        $rolId = $this->input->get_request_header('X-Rol-Id', true);
        if (empty($rolId)) {
            $rolId = $_SERVER['HTTP_X_ROL_ID'] ?? ($_SERVER['HTTP_X_Rol_Id'] ?? '');
        }

        if (empty($userId) || empty($rolId)) {
            $this->output
                ->set_status_header(401)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'No se encontraron las credenciales de usuario en la petición.']))
                ->_display();
            exit();
        }

        $permissions = $this->get_effective_permissions($userId, $rolId, 'SISVEN');
        $hasCxc = false;
        $hasVac = false;
        $hasClientes = false;

        foreach ($permissions as $p) {
            if (intval($p[$action] ?? 0) === 1) {
                if (strcasecmp($p['nombre_modulo'], 'Cuentas por Cobrar') === 0) {
                    $hasCxc = true;
                } elseif (
                    strcasecmp($p['nombre_modulo'], 'Cobros de Crédito') === 0 ||
                    strcasecmp($p['nombre_modulo'], 'Ventas a Crédito') === 0
                ) {
                    $hasVac = true;
                } elseif (strcasecmp($p['nombre_modulo'], 'Clientes') === 0) {
                    $hasClientes = true;
                }
            }
        }

        if ($hasCxc) {
            return 'Cuentas por Cobrar';
        }
        if ($hasVac) {
            return 'Cobros de Crédito';
        }
        if ($action === 'ver' && $hasClientes) {
            return 'Clientes';
        }

        $this->output
            ->set_status_header(403)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'error' => "Acceso Denegado. No tienes permisos para '$action' en Cuentas por Cobrar, Cobros de Crédito ni Clientes."
            ]))
            ->_display();
        exit();
    }

    /**
     * Lista las ventas a crédito según el estado solicitado.
     * Los cajeros (rol distinto de Administrador) solo ven las ventas a crédito de su sucursal activa.
     * Parámetro GET "estado": pendiente (por defecto) | pagado | todos.
     * Parámetro GET "tipo": minorista (excluye ventas [MAYOR]) | todos.
     */
    public function lista()
    {
        $grantedModule = $this->checkCreditPermission('ver');
        $ctx = $this->getRequestContext();

        // Validar el estado recibido contra una lista blanca
        $estado = strtolower(trim((string) $this->input->get('estado', true)));
        if (!in_array($estado, ['pendiente', 'pagado', 'todos'], true)) {
            $estado = 'pendiente';
        }

        $tipo = strtolower(trim((string) $this->input->get('tipo', true)));
        // Si solo tiene permiso de Cobros de Crédito o se pidió explícitamente minorista, excluir ventas por mayor
        $soloMinorista = ($tipo === 'minorista' || $grantedModule === 'Cobros de Crédito');

        $this->db->select('v.idventa, v.id AS nro_venta, v.idneg, v.idcliente, v.fecha, v.cliente, v.nit, v.telefono, v.vendedor, v.total, v.pago, v.saldo, v.comentario, d.nombre AS sucursal, d.direccion AS sucursal_direccion, d.telefonos AS sucursal_telefonos, d.tipo_reporte AS sucursal_tipo_reporte');
        $this->db->from('ventas v');
        $this->db->join('depositos d', 'v.idneg = d.id', 'left');
        $this->db->where('(v.estado IS NULL OR v.estado != "ANULADO")', null, false);

        if ($soloMinorista) {
            $this->db->where('(v.comentario IS NULL OR v.comentario NOT LIKE "%[MAYOR]%")', null, false);
        }

        // Restringir por sucursal activa para cajeros (no administradores)
        if ($ctx['rol_id'] !== 1 && $ctx['branch_id'] > 0) {
            $this->db->where('v.idneg', $ctx['branch_id']);
        } else {
            $branchFilter = intval($this->input->get('sucursal', true));
            if ($branchFilter > 0) {
                $this->db->where('v.idneg', $branchFilter);
            }
        }

        if ($estado === 'pendiente') {
            $this->db->where('v.saldo >', 0);
        } elseif ($estado === 'pagado') {
            $this->db->where('v.saldo <=', 0);
            $this->db->where('v.idventa IN (SELECT DISTINCT pv.idventa FROM pagos_ventas pv)', null, false);
        } else {
            // Todos: pendientes + pagadas que tuvieron abonos a crédito
            $this->db->group_start();
            $this->db->where('v.saldo >', 0);
            $this->db->or_where('v.idventa IN (SELECT DISTINCT pv.idventa FROM pagos_ventas pv)', null, false);
            $this->db->group_end();
        }

        $this->db->order_by('v.fecha', 'DESC');
        $query = $this->db->get();

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode($query->result()));
    }

    /**
     * Registra un nuevo abono/pago sobre una venta a crédito.
     * Soporta todos los métodos de pago de SISVEN (incluyendo Gift Card y pagos mixtos)
     * y suma el cobro al cierre de caja del cajero.
     */
    public function registrar_pago()
    {
        $grantedModule = $this->checkCreditPermission('crear');
        $ctx = $this->getRequestContext();

        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['idventa']) || empty($data['monto'])) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'Datos incompletos']));
        }

        $monto = round(floatval($data['monto']), 2);
        if ($monto <= 0) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'El monto debe ser mayor a cero']));
        }

        $venta = $this->db->where('idventa', $data['idventa'])->get('ventas')->row();
        if (!$venta) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(404)
                ->set_output(json_encode(['error' => 'Venta no encontrada']));
        }

        // Validar que el cajero solo cobre cuentas de su propia sucursal
        if ($ctx['rol_id'] !== 1 && $ctx['branch_id'] > 0 && intval($venta->idneg) !== $ctx['branch_id']) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['error' => 'Solo puedes cobrar ventas a crédito pertenecientes a tu sucursal.']));
        }

        // Si el usuario solo tiene permiso de Cobros de Crédito, impedir cobrar ventas mayoristas
        if ($grantedModule === 'Cobros de Crédito' && !empty($venta->comentario) && stripos($venta->comentario, '[MAYOR]') !== false) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(403)
                ->set_output(json_encode(['error' => 'Esta venta corresponde a Ventas por Mayor y no puede cobrarse desde Cobros de Crédito.']));
        }

        if ($monto > round(floatval($venta->saldo), 2) + 0.001) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'El abono no puede superar el saldo actual']));
        }

        $headerUserId = $this->input->get_request_header('X-User-Id', true);
        if (empty($headerUserId)) {
            $headerUserId = $_SERVER['HTTP_X_USER_ID'] ?? ($_SERVER['HTTP_X_User_Id'] ?? '');
        }
        $userId = !empty($headerUserId) ? intval($headerUserId) : (!empty($data['usuario_id']) ? intval($data['usuario_id']) : 1);

        $metodoPago = trim((string) ($data['metodo_pago'] ?? 'Efectivo'));
        $pagoMixto = isset($data['pagomixto']) && trim((string) $data['pagomixto']) !== '' ? trim((string) $data['pagomixto']) : null;
        $giftcardCode = isset($data['giftcard_codigo']) ? strtoupper(trim((string) $data['giftcard_codigo'])) : '';
        $giftcardAmount = isset($data['giftcard_monto']) ? round(floatval($data['giftcard_monto']), 2) : 0.0;
        $usesGiftcard = ($giftcardCode !== '' || $giftcardAmount > 0 || stripos($metodoPago, 'GIFTCARD') !== false);

        if ($usesGiftcard) {
            if ($giftcardCode === '' || $giftcardAmount <= 0) {
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'Debe indicar un código de Gift Card y un monto válido.']));
            }
            $gcCheck = $this->db->where('codigo', $giftcardCode)->get('gift_cards')->row();
            if (!$gcCheck || $gcCheck->estado !== 'Activa' || round(floatval($gcCheck->saldo_actual), 2) < $giftcardAmount) {
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'La Gift Card no está activa o no cuenta con saldo suficiente.']));
            }
        }

        $this->db->trans_start();
        $lotePagoInd = 'IND-' . date('YmdHis') . '-' . substr(uniqid(), -4);
        $this->db->insert('pagos_ventas', [
            'idventa' => $data['idventa'],
            'monto' => $monto,
            'metodo_pago' => $metodoPago,
            'pagomixto' => $pagoMixto,
            'sucursal_id' => $ctx['branch_id'] > 0 ? $ctx['branch_id'] : intval($venta->idneg),
            'giftcard_codigo' => $usesGiftcard ? $giftcardCode : null,
            'lote_pago' => $lotePagoInd,
            'usuario_id' => $userId,
            'comentario' => $data['comentario'] ?? ''
        ]);
        $pago_id = $this->db->insert_id();

        // Descontar saldo de Gift Card y registrar EGRESO en gift_card_movimientos si aplica
        if ($usesGiftcard) {
            $gcLocked = $this->db->query(
                'SELECT * FROM gift_cards WHERE codigo = ? FOR UPDATE',
                [$giftcardCode]
            )->row();

            if (!$gcLocked || $gcLocked->estado !== 'Activa' || round(floatval($gcLocked->saldo_actual), 2) < $giftcardAmount) {
                $this->db->trans_rollback();
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'Saldo insuficiente en la Gift Card al procesar el abono.']));
            }

            $prevBalance = round(floatval($gcLocked->saldo_actual), 2);
            $newBalance = round($prevBalance - $giftcardAmount, 2);

            $this->db->where('id', intval($gcLocked->id))->update('gift_cards', [
                'saldo_actual' => $newBalance
            ]);

            $this->db->insert('gift_card_movimientos', [
                'gift_card_id' => intval($gcLocked->id),
                'cliente_id' => !empty($venta->idcliente) ? intval($venta->idcliente) : (!empty($gcLocked->cliente_id) ? intval($gcLocked->cliente_id) : null),
                'tipo_movimiento' => 'EGRESO',
                'monto' => $giftcardAmount,
                'saldo_anterior' => $prevBalance,
                'saldo_posterior' => $newBalance,
                'venta_id' => intval($venta->id),
                'nro_factura' => 'ABONO-' . $pago_id,
                'usuario_id' => $userId,
                'observaciones' => 'Cobro cuota venta a crédito VTA-' . $venta->id . ' (' . $metodoPago . ')',
                'fecha_movimiento' => date('Y-m-d H:i:s')
            ]);
        }

        $nuevo_pago = round(floatval($venta->pago) + $monto, 2);
        $nuevo_saldo = max(0.0, round(floatval($venta->saldo) - $monto, 2));
        $this->db->where('idventa', $data['idventa'])->update('ventas', [
            'pago' => $nuevo_pago,
            'saldo' => $nuevo_saldo
        ]);
        $this->db->trans_complete();

        if ($this->db->trans_status() === false) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(500)
                ->set_output(json_encode(['error' => 'Error al procesar pago']));
        }

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode([
                'message' => 'Pago registrado exitosamente',
                'pago_id' => $pago_id
            ]));
    }

    /**
     * Registra un cobro consolidado a un cliente aplicando el método PEPS (FIFO):
     * cubre primero la venta a crédito más antigua y avanza cronológicamente hasta agotar el monto.
     * POST /CuentasCobrar/registrar_pago_peps
     */
    public function registrar_pago_peps()
    {
        $grantedModule = $this->checkCreditPermission('crear');
        $ctx = $this->getRequestContext();

        $data = json_decode(file_get_contents('php://input'), true);
        $idcliente = isset($data['idcliente']) ? intval($data['idcliente']) : 0;
        $clienteNombre = trim((string) ($data['cliente'] ?? ''));
        $montoTotal = round(floatval($data['monto'] ?? 0), 2);

        if (($idcliente <= 0 && $clienteNombre === '') || $montoTotal <= 0) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'Cliente y monto mayor a 0 son obligatorios.']));
        }

        $headerUserId = $this->input->get_request_header('X-User-Id', true);
        if (empty($headerUserId)) {
            $headerUserId = $_SERVER['HTTP_X_USER_ID'] ?? ($_SERVER['HTTP_X_User_Id'] ?? '');
        }
        $userId = !empty($headerUserId) ? intval($headerUserId) : (!empty($data['usuario_id']) ? intval($data['usuario_id']) : 1);

        $metodoPago = trim((string) ($data['metodo_pago'] ?? 'EFECTIVO'));
        $pagoMixto = isset($data['pagomixto']) && trim((string) $data['pagomixto']) !== '' ? trim((string) $data['pagomixto']) : null;
        $giftcardCode = isset($data['giftcard_codigo']) ? strtoupper(trim((string) $data['giftcard_codigo'])) : '';
        $giftcardAmount = isset($data['giftcard_monto']) ? round(floatval($data['giftcard_monto']), 2) : 0.0;
        $usesGiftcard = ($giftcardCode !== '' || $giftcardAmount > 0 || stripos($metodoPago, 'GIFTCARD') !== false);
        $comentario = trim((string) ($data['comentario'] ?? ''));

        if ($usesGiftcard) {
            if ($giftcardCode === '' || $giftcardAmount <= 0) {
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'Debe indicar un código de Gift Card y un monto válido.']));
            }
            $gcCheck = $this->db->where('codigo', $giftcardCode)->get('gift_cards')->row();
            if (!$gcCheck || $gcCheck->estado !== 'Activa' || round(floatval($gcCheck->saldo_actual), 2) < $giftcardAmount) {
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'La Gift Card no está activa o no cuenta con saldo suficiente.']));
            }
        }

        // Extraer cuánto del pago total corresponde a efectivo (para distribuir sin duplicar en Cierre de Caja)
        $cashRemaining = 0.0;
        if (!empty($pagoMixto)) {
            if (preg_match('/EFECTIVO:\s*([\d,.]+)/i', $pagoMixto, $mCash)) {
                $cashRemaining = round(floatval(str_replace(',', '', $mCash[1])), 2);
            }
        } elseif (stripos($metodoPago, 'efectivo') !== false) {
            $cashRemaining = $montoTotal;
        }

        $this->db->trans_begin();

        // Buscar todas las ventas pendientes del cliente en orden PEPS (más antigua primero) con bloqueo FOR UPDATE
        $whereSql = "v.saldo > 0 AND (v.estado IS NULL OR v.estado != 'ANULADO')";
        $params = [];

        if ($idcliente > 0) {
            $whereSql .= " AND v.idcliente = ?";
            $params[] = $idcliente;
        } else {
            $whereSql .= " AND v.cliente = ?";
            $params[] = $clienteNombre;
        }

        if ($ctx['rol_id'] !== 1 && $ctx['branch_id'] > 0) {
            $whereSql .= " AND v.idneg = ?";
            $params[] = $ctx['branch_id'];
        }

        if ($grantedModule === 'Cobros de Crédito') {
            $whereSql .= " AND (v.comentario IS NULL OR v.comentario NOT LIKE '%[MAYOR]%')";
        }

        $ventasPendientes = $this->db->query(
            "SELECT v.* FROM ventas v WHERE {$whereSql} ORDER BY v.fecha ASC, v.id ASC FOR UPDATE",
            $params
        )->result();

        if (empty($ventasPendientes)) {
            $this->db->trans_rollback();
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(404)
                ->set_output(json_encode(['error' => 'El cliente no tiene cuentas pendientes por cobrar.']));
        }

        $saldoTotalAnterior = 0.0;
        foreach ($ventasPendientes as $vp) {
            $saldoTotalAnterior = round($saldoTotalAnterior + floatval($vp->saldo), 2);
        }

        if ($montoTotal > $saldoTotalAnterior + 0.001) {
            $this->db->trans_rollback();
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode([
                    'error' => 'El monto (Bs ' . number_format($montoTotal, 2) . ') supera la deuda total del cliente (Bs ' . number_format($saldoTotalAnterior, 2) . ').'
                ]));
        }

        // Descontar Gift Card si corresponde (una sola vez por el monto total de Gift Card)
        $gcCardId = null;
        if ($usesGiftcard) {
            $gcLocked = $this->db->query(
                'SELECT * FROM gift_cards WHERE codigo = ? FOR UPDATE',
                [$giftcardCode]
            )->row();

            if (!$gcLocked || $gcLocked->estado !== 'Activa' || round(floatval($gcLocked->saldo_actual), 2) < $giftcardAmount) {
                $this->db->trans_rollback();
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => 'Saldo insuficiente en la Gift Card al procesar el cobro.']));
            }

            $gcCardId = intval($gcLocked->id);
            $prevGcBalance = round(floatval($gcLocked->saldo_actual), 2);
            $newGcBalance = round($prevGcBalance - $giftcardAmount, 2);

            $this->db->where('id', $gcCardId)->update('gift_cards', ['saldo_actual' => $newGcBalance]);
            $this->db->insert('gift_card_movimientos', [
                'gift_card_id' => $gcCardId,
                'cliente_id' => $idcliente > 0 ? $idcliente : (!empty($gcLocked->cliente_id) ? intval($gcLocked->cliente_id) : null),
                'tipo_movimiento' => 'EGRESO',
                'monto' => $giftcardAmount,
                'saldo_anterior' => $prevGcBalance,
                'saldo_posterior' => $newGcBalance,
                'venta_id' => intval($ventasPendientes[0]->id),
                'nro_factura' => 'COB-' . date('YmdHis'),
                'usuario_id' => $userId,
                'observaciones' => substr('Cobro cuenta por cobrar cliente ' . ($clienteNombre ?: $ventasPendientes[0]->cliente) . ' (' . $metodoPago . ')', 0, 255),
                'fecha_movimiento' => date('Y-m-d H:i:s')
            ]);
        }

        // Aplicar el monto cronológicamente (PEPS: primera compra pendiente -> siguientes)
        $restante = $montoTotal;
        $distribucion = [];
        $primerPagoId = null;
        $lotePagoBatch = 'COB-' . date('YmdHis') . '-' . substr(uniqid(), -4);

        foreach ($ventasPendientes as $venta) {
            if ($restante <= 0.001) {
                break;
            }

            $saldoPrevio = round(floatval($venta->saldo), 2);
            $aplicar = round(min($restante, $saldoPrevio), 2);
            if ($aplicar <= 0) {
                continue;
            }

            // Asignar la porción de efectivo correspondiente a este recibo para que Caja.php sume el total exacto
            $cashForRow = round(min($cashRemaining, $aplicar), 2);
            $cashRemaining = round(max(0.0, $cashRemaining - $cashForRow), 2);
            $nonCashForRow = round(max(0.0, $aplicar - $cashForRow), 2);

            $rowPagoMixto = null;
            if (!empty($pagoMixto)) {
                $rowPagoMixto = 'EFECTIVO: ' . number_format($cashForRow, 2, '.', '') . ' | OTRO: ' . number_format($nonCashForRow, 2, '.', '');
            }

            $this->db->insert('pagos_ventas', [
                'idventa' => $venta->idventa,
                'monto' => $aplicar,
                'metodo_pago' => $metodoPago,
                'pagomixto' => $rowPagoMixto,
                'sucursal_id' => $ctx['branch_id'] > 0 ? $ctx['branch_id'] : intval($venta->idneg),
                'giftcard_codigo' => $usesGiftcard ? $giftcardCode : null,
                'lote_pago' => $lotePagoBatch,
                'usuario_id' => $userId,
                'comentario' => trim($comentario)
            ]);
            $pagoId = intval($this->db->insert_id());
            if ($primerPagoId === null) {
                $primerPagoId = $pagoId;
            }

            $nuevoPago = round(floatval($venta->pago) + $aplicar, 2);
            $nuevoSaldo = max(0.0, round($saldoPrevio - $aplicar, 2));

            $this->db->where('idventa', $venta->idventa)->update('ventas', [
                'pago' => $nuevoPago,
                'saldo' => $nuevoSaldo
            ]);

            $distribucion[] = [
                'pago_id' => $pagoId,
                'nro_venta' => intval($venta->id),
                'idventa' => $venta->idventa,
                'fecha' => $venta->fecha,
                'total_venta' => round(floatval($venta->total), 2),
                'saldo_anterior' => $saldoPrevio,
                'monto_aplicado' => $aplicar,
                'saldo_restante' => $nuevoSaldo,
                'estado_final' => $nuevoSaldo <= 0.001 ? 'PAGADO' : 'PARCIAL'
            ];

            $restante = round($restante - $aplicar, 2);
        }

        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(500)
                ->set_output(json_encode(['error' => 'Error al procesar el cobro en la base de datos.']));
        }

        $this->db->trans_commit();

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode([
                'message' => 'Cobro registrado exitosamente en ' . count($distribucion) . ' recibo(s).',
                'pago_id' => $primerPagoId,
                'total_abonado' => $montoTotal,
                'saldo_total_anterior' => $saldoTotalAnterior,
                'saldo_total_restante' => max(0.0, round($saldoTotalAnterior - $montoTotal, 2)),
                'distribucion' => $distribucion
            ]));
    }

    /**
     * Genera el Kardex / Estado de Cuenta cronológico de un cliente,
     * mostrando todas sus compras (contado y crédito), adelantos iniciales y pagos/amortizaciones
     * agrupados por lote de pago con saldo acumulado en tiempo real.
     * GET /CuentasCobrar/kardex_cliente?idcliente=X&cliente=...&desde=YYYY-MM-DD&hasta=YYYY-MM-DD
     */
    public function kardex_cliente()
    {
        $grantedModule = $this->checkCreditPermission('ver');
        $ctx = $this->getRequestContext();

        $idcliente = intval($this->input->get('idcliente', true));
        $clienteNombre = trim((string) $this->input->get('cliente', true));
        $desde = trim((string) $this->input->get('desde', true));
        $hasta = trim((string) $this->input->get('hasta', true));
        $tipo = strtolower(trim((string) $this->input->get('tipo', true)));
        $soloMinorista = ($tipo === 'minorista' || $grantedModule === 'Cobros de Crédito');

        if ($idcliente <= 0 && $clienteNombre === '') {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'Debe especificar idcliente o nombre del cliente.']));
        }

        // 1. Obtener todas las ventas válidas del cliente (tanto al contado como al crédito)
        $this->db->select('v.id AS nro_venta, v.idventa, v.fecha, v.total, v.pago, v.saldo, v.formapago, v.comentario, d.nombre AS sucursal');
        $this->db->from('ventas v');
        $this->db->join('depositos d', 'v.idneg = d.id', 'left');
        $this->db->where('(v.estado IS NULL OR v.estado != "ANULADO")', null, false);

        if ($idcliente > 0) {
            $this->db->where('v.idcliente', $idcliente);
        } else {
            $this->db->where('v.cliente', $clienteNombre);
        }

        if ($ctx['rol_id'] !== 1 && $ctx['branch_id'] > 0) {
            $this->db->where('v.idneg', $ctx['branch_id']);
        }

        if ($soloMinorista) {
            $this->db->where('(v.comentario IS NULL OR v.comentario NOT LIKE "%[MAYOR]%")', null, false);
        }

        $this->db->order_by('v.fecha', 'ASC');
        $this->db->order_by('v.id', 'ASC');
        $ventas = $this->db->get()->result();

        if (empty($ventas)) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(200)
                ->set_output(json_encode([
                    'movimientos' => [],
                    'resumen' => [
                        'total_cargos' => 0,
                        'total_abonos' => 0,
                        'saldo_actual' => 0,
                        'total_movimientos' => 0
                    ]
                ]));
        }

        $idventas = [];
        $ventaByIdventa = [];
        $recibosPendientes = 0;
        foreach ($ventas as $v) {
            $idventas[] = $v->idventa;
            $ventaByIdventa[$v->idventa] = $v;
            if (floatval($v->saldo) > 0.009) {
                $recibosPendientes++;
            }
        }

        // 2. Obtener todos los pagos registrados en pagos_ventas para esas ventas
        $pagos = $this->db
            ->select('pv.id, pv.idventa, pv.monto, pv.fecha_pago, pv.metodo_pago, pv.pagomixto, pv.lote_pago, pv.usuario_id, pv.comentario, COALESCE(u.nombre, CONCAT("Usuario #", pv.usuario_id)) AS cajero_nombre', false)
            ->from('pagos_ventas pv')
            ->join('vendedores u', 'pv.usuario_id = u.id', 'left')
            ->where_in('pv.idventa', $idventas)
            ->order_by('pv.fecha_pago', 'ASC')
            ->order_by('pv.id', 'ASC')
            ->get()
            ->result();

        // Sumar pagos registrados por cada venta para deducir si hubo un pago inicial al momento de la compra
        $sumPagosPorVenta = [];
        $gruposPago = [];

        foreach ($pagos as $p) {
            $sumPagosPorVenta[$p->idventa] = round(($sumPagosPorVenta[$p->idventa] ?? 0) + floatval($p->monto), 2);

            // Agrupar pagos hechos en un mismo cobro global (por lote_pago o por fecha/usuario/método si es histórico)
            $groupKey = !empty($p->lote_pago)
                ? 'lote:' . $p->lote_pago
                : 'ts:' . substr((string) $p->fecha_pago, 0, 19) . '|u:' . intval($p->usuario_id) . '|m:' . strtoupper(trim((string) $p->metodo_pago));

            if (!isset($gruposPago[$groupKey])) {
                $gruposPago[$groupKey] = [
                    'pago_id' => intval($p->id),
                    'fecha' => $p->fecha_pago,
                    'metodo_pago' => $p->metodo_pago ?: 'Efectivo',
                    'cajero' => $p->cajero_nombre,
                    'comentario' => trim((string) ($p->comentario ?? '')),
                    'monto_total' => 0.0,
                    'aplicaciones' => []
                ];
            }

            $gruposPago[$groupKey]['monto_total'] = round($gruposPago[$groupKey]['monto_total'] + floatval($p->monto), 2);
            $vRef = $ventaByIdventa[$p->idventa] ?? null;
            $nroV = $vRef ? intval($vRef->nro_venta) : $p->idventa;
            $totalVRef = $vRef ? round(floatval($vRef->total), 2) : 0.0;
            $gruposPago[$groupKey]['aplicaciones'][] = [
                'nro_venta' => $nroV,
                'monto' => round(floatval($p->monto), 2),
                'total_venta' => $totalVRef
            ];
            if (!isset($gruposPago[$groupKey]['ventas_ref'][$p->idventa])) {
                $gruposPago[$groupKey]['ventas_ref'][$p->idventa] = $totalVRef;
            }
        }

        // 3. Construir lista unificada de movimientos cronológicos
        $rawMovements = [];

        foreach ($ventas as $v) {
            $totalV = round(floatval($v->total), 2);
            $pagoV = round(floatval($v->pago), 2);
            $saldoV = round(floatval($v->saldo), 2);
            $pagosEnTabla = round(floatval($sumPagosPorVenta[$v->idventa] ?? 0), 2);
            $formaLower = strtolower(trim((string) ($v->formapago ?? '')));

            // Determinar si la venta fue al crédito o al contado
            $esCredito = ($formaLower === 'credito' || $saldoV > 0.009 || $pagosEnTabla > 0.009);

            if (!$esCredito) {
                // Venta al Contado: refleja Cargo y Abono por el mismo monto para no alterar el saldo pendiente
                $rawMovements[] = [
                    'sort_ts' => strtotime($v->fecha),
                    'sort_order' => 1,
                    'fecha' => $v->fecha,
                    'tipo' => 'CONTADO',
                    'tipo_label' => 'Venta al Contado',
                    'documento' => 'Venta #' . $v->nro_venta,
                    'sucursal' => $v->sucursal ?: 'General',
                    'metodo' => $v->formapago ? strtoupper((string) $v->formapago) : 'CONTADO',
                    'detalle' => trim((string) ($v->comentario ?? '')) !== ''
                        ? trim((string) $v->comentario)
                        : 'Movimiento saldado al contado',
                    'cajero' => '-',
                    'debe' => $totalV,
                    'haber' => $totalV,
                    'monto_compra_ref' => $totalV
                ];
                continue;
            }

            $adelantoInicial = round(max(0.0, $pagoV - $pagosEnTabla), 2);

            // Venta al Crédito: consolida el monto comprado (debe) y su pago inicial (haber) en la misma fila
            $detalleCredito = trim((string) ($v->comentario ?? ''));
            if ($adelantoInicial > 0.009) {
                $notaInicial = 'Incluye pago inicial de Bs ' . number_format($adelantoInicial, 2) . ' al momento de la venta';
                $detalleCredito = $detalleCredito !== '' ? ($detalleCredito . ' • ' . $notaInicial) : $notaInicial;
            }

            $rawMovements[] = [
                'sort_ts' => strtotime($v->fecha),
                'sort_order' => 1,
                'fecha' => $v->fecha,
                'tipo' => 'CREDITO',
                'tipo_label' => $adelantoInicial > 0.009 ? 'Venta al Crédito (Pago Parcial)' : 'Venta al Crédito',
                'documento' => 'Venta #' . $v->nro_venta,
                'sucursal' => $v->sucursal ?: 'General',
                'metodo' => $adelantoInicial > 0.009 ? 'Crédito + Pago Inicial' : 'Crédito',
                'detalle' => $detalleCredito,
                'cajero' => '-',
                'debe' => $totalV,
                'haber' => $adelantoInicial,
                'monto_compra_ref' => $totalV
            ];
        }

        // Agregar cada grupo de pago/amortización posterior como un solo movimiento consolidado
        foreach ($gruposPago as $grp) {
            $partes = [];
            foreach ($grp['aplicaciones'] as $ap) {
                $partes[] = 'Venta #' . $ap['nro_venta'] . ' (Bs ' . number_format($ap['monto'], 2) . ')';
            }
            $detalleAplicado = 'Aplicado a: ' . implode(', ', $partes);
            if ($grp['comentario'] !== '') {
                $detalleAplicado .= ' • Obs: ' . $grp['comentario'];
            }
            $montoCompraRef = 0.0;
            foreach (($grp['ventas_ref'] ?? []) as $tv) {
                $montoCompraRef = round($montoCompraRef + floatval($tv), 2);
            }

            $rawMovements[] = [
                'sort_ts' => strtotime($grp['fecha']),
                'sort_order' => 3,
                'fecha' => $grp['fecha'],
                'tipo' => 'PAGO',
                'tipo_label' => count($grp['aplicaciones']) > 1 ? 'Abono a deuda (Múltiple)' : 'Abono a deuda',
                'documento' => 'Recibo #' . $grp['pago_id'],
                'sucursal' => '-',
                'metodo' => $grp['metodo_pago'],
                'detalle' => $detalleAplicado,
                'cajero' => $grp['cajero'],
                'debe' => 0.0,
                'haber' => $grp['monto_total'],
                'monto_compra_ref' => $montoCompraRef
            ];
        }

        // Ordenar cronológicamente
        usort($rawMovements, function ($a, $b) {
            if ($a['sort_ts'] === $b['sort_ts']) {
                return $a['sort_order'] <=> $b['sort_order'];
            }
            return $a['sort_ts'] <=> $b['sort_ts'];
        });

        // 4. Calcular saldo acumulado y aplicar filtro opcional de fechas (desde / hasta)
        $saldoAnterior = 0.0;
        $debeAnterior = 0.0;
        $haberAnterior = 0.0;
        $movimientosFinal = [];

        foreach ($rawMovements as $m) {
            $fechaSolo = date('Y-m-d', $m['sort_ts']);
            if ($desde !== '' && $fechaSolo < $desde) {
                $debeAnterior = round($debeAnterior + $m['debe'], 2);
                $haberAnterior = round($haberAnterior + $m['haber'], 2);
                $saldoAnterior = round($debeAnterior - $haberAnterior, 2);
                continue;
            }
            if ($hasta !== '' && $fechaSolo > $hasta) {
                continue;
            }
            $movimientosFinal[] = $m;
        }

        $resultado = [];
        $saldoAcumulado = $saldoAnterior;
        $totalCargos = $debeAnterior;
        $totalAbonos = $haberAnterior;

        if ($desde !== '' && ($debeAnterior > 0 || $haberAnterior > 0)) {
            $resultado[] = [
                'fecha' => $desde . ' 00:00:00',
                'tipo' => 'ANTERIOR',
                'tipo_label' => 'Saldo Anterior',
                'documento' => '-',
                'sucursal' => '-',
                'metodo' => '-',
                'detalle' => 'Saldo arrastrado antes del ' . $desde,
                'cajero' => '-',
                'debe' => $debeAnterior,
                'haber' => $haberAnterior,
                'saldo' => $saldoAnterior
            ];
        }

        foreach ($movimientosFinal as $m) {
            $saldoAcumulado = round($saldoAcumulado + $m['debe'] - $m['haber'], 2);
            $totalCargos = round($totalCargos + $m['debe'], 2);
            $totalAbonos = round($totalAbonos + $m['haber'], 2);
            unset($m['sort_ts'], $m['sort_order']);
            $m['saldo'] = $saldoAcumulado;
            $resultado[] = $m;
        }

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode([
                'movimientos' => $resultado,
                'resumen' => [
                    'total_cargos' => $totalCargos,
                    'total_abonos' => $totalAbonos,
                    'saldo_actual' => $saldoAcumulado,
                    'total_movimientos' => count($resultado),
                    'recibos_pendientes' => $recibosPendientes
                ]
            ]));
    }

    /**
     * Consulta el historial de pagos asociados a una venta.
     * Incluye automáticamente la amortización/pago inicial realizado al momento de la venta
     * cuando ventas.pago supera la suma de los abonos registrados en pagos_ventas.
     */
    public function historial($idventa)
    {
        $this->checkCreditPermission('ver');

        if (empty($idventa)) {
            return $this->output
                ->set_content_type('application/json')
                ->set_status_header(400)
                ->set_output(json_encode(['error' => 'ID de venta requerido']));
        }

        $this->db->select("pv.*, COALESCE(NULLIF(TRIM(u.nombre), ''), CONCAT('Usuario #', pv.usuario_id), 'No registrado') AS usuario_nombre", false);
        $this->db->from('pagos_ventas pv');
        $this->db->join('vendedores u', 'pv.usuario_id = u.id', 'left');
        $this->db->where('pv.idventa', $idventa);
        $this->db->order_by('pv.fecha_pago', 'DESC');
        $pagos = $this->db->get()->result_array();

        $sumPagosTabla = 0.0;
        foreach ($pagos as $p) {
            $sumPagosTabla = round($sumPagosTabla + floatval($p['monto'] ?? 0), 2);
        }

        // Verificar si existió un pago/amortización inicial al momento de registrar la venta
        $venta = $this->db
            ->select("v.id, v.idventa, v.fecha, v.pago, v.formapago, v.vendedor, COALESCE(NULLIF(TRIM(u.nombre), ''), NULLIF(TRIM(v.vendedor), ''), 'No registrado') AS vendedor_nombre", false)
            ->from('ventas v')
            ->join('vendedores u', 'CAST(u.id AS CHAR) = TRIM(v.vendedor)', 'left', false)
            ->where('v.idventa', $idventa)
            ->limit(1)
            ->get()
            ->row();

        if ($venta) {
            $pagoVenta = round(floatval($venta->pago ?? 0), 2);
            $adelantoInicial = round($pagoVenta - $sumPagosTabla, 2);

            if ($adelantoInicial > 0.009) {
                $pagos[] = [
                    'id' => 'INI-' . intval($venta->id),
                    'idventa' => $idventa,
                    'monto' => $adelantoInicial,
                    'fecha_pago' => $venta->fecha,
                    'metodo_pago' => 'Amortización Inicial',
                    'usuario_id' => is_numeric($venta->vendedor) ? intval($venta->vendedor) : null,
                    'usuario_nombre' => $venta->vendedor_nombre ?: 'No registrado',
                    'comentario' => 'Pago inicial registrado al momento de realizar la venta #' . intval($venta->id),
                    'es_inicial' => true
                ];
            }
        }

        return $this->output
            ->set_content_type('application/json')
            ->set_status_header(200)
            ->set_output(json_encode($pagos));
    }
}
