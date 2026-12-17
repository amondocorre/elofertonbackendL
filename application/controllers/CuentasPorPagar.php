<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class CuentasPorPagar extends MY_Controller {

    public function __construct()
    {
        parent::__construct();
        $this->load->database();
        $this->ensure_reversal_columns();
    }

    /**
     * Asegura que la tabla cuentas_por_pagar_pagos tenga columnas de auditoría para reversiones.
     */
    private function ensure_reversal_columns()
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $prevDebug = $this->db->db_debug;
        $this->db->db_debug = false;

        $cols = [];
        $q = $this->db->query('SHOW COLUMNS FROM cuentas_por_pagar_pagos');
        if ($q) {
            foreach ($q->result_array() as $col) {
                $cols[strtolower($col['Field'])] = true;
            }
        }

        if (!isset($cols['estado'])) {
            $this->db->query("ALTER TABLE cuentas_por_pagar_pagos ADD COLUMN estado VARCHAR(20) NOT NULL DEFAULT 'Activo'");
        }
        if (!isset($cols['motivo_reversion'])) {
            $this->db->query('ALTER TABLE cuentas_por_pagar_pagos ADD COLUMN motivo_reversion TEXT NULL');
        }
        if (!isset($cols['usuario_reversion_id'])) {
            $this->db->query('ALTER TABLE cuentas_por_pagar_pagos ADD COLUMN usuario_reversion_id INT NULL');
        }
        if (!isset($cols['fecha_reversion'])) {
            $this->db->query('ALTER TABLE cuentas_por_pagar_pagos ADD COLUMN fecha_reversion DATETIME NULL');
        }

        $this->db->db_debug = $prevDebug;
    }

    /**
     * Sirve de forma segura un archivo de respaldo/comprobante de pago subido en uploads/comprobantes_pagos/
     * mediante ruta PHP para garantizar compatibilidad en local y en producción.
     * GET /CuentasPorPagar/ver_comprobante?file=nombre_archivo.pdf
     */
    public function ver_comprobante($filename = null)
    {
        $requested = $this->input->get('file', true);
        if (empty($requested) && !empty($filename)) {
            $requested = $filename;
        }

        $cleanName = basename(rawurldecode(trim((string) $requested)));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Nombre de archivo inválido.']));
        }

        $candidatePaths = [
            FCPATH . 'uploads/comprobantes_pagos/' . $cleanName,
            realpath(APPPATH . '../uploads/comprobantes_pagos') . DIRECTORY_SEPARATOR . $cleanName,
        ];

        $filePath = null;
        foreach ($candidatePaths as $path) {
            if ($path && is_file($path) && is_readable($path)) {
                $filePath = $path;
                break;
            }
        }

        if (!$filePath) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Comprobante de pago no encontrado en el servidor.']));
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mimeMap = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];
        $mimeType = $mimeMap[$ext] ?? (function_exists('mime_content_type') ? mime_content_type($filePath) : 'application/octet-stream');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Access-Control-Allow-Origin: *');
        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: inline; filename="' . str_replace('"', '', $cleanName) . '"');
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: private, max-age=3600');
        readfile($filePath);
        exit();
    }

    public function listar()
    {
        $this->check_permission('Cuentas por Pagar', 'ver');
        $this->db->select('cpp.*, cf.nro_comprobante, cf.monto_total, cf.fecha_factura, p.id as pedido_id, pr.nombre as proveedor_nombre, pr.id as proveedor_id');
        $this->db->from('cuentas_por_pagar cpp');
        $this->db->join('compras_facturas cf', 'cpp.factura_id = cf.id', 'left');
        $this->db->join('pedidos p', 'cf.pedido_id = p.id', 'left');
        $this->db->join('proveedores pr', 'p.proveedor_id = pr.id', 'left');
        
        $this->db->order_by('cf.fecha_factura', 'DESC');
        $query = $this->db->get();
        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($query->result_array()));
    }

    public function registrar_pago()
    {
        $this->check_permission('Cuentas por Pagar', 'eliminar');
        
        $cuentaId = intval($this->input->post('cuenta_id'));
        $montoPagado = floatval($this->input->post('monto_pagado'));
        $nota = trim($this->input->post('nota') ?? '');
        $metodo = trim($this->input->post('metodo_pago') ?? 'Efectivo');
        
        if (empty($cuentaId) || empty($montoPagado)) {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!empty($data)) {
                $cuentaId = intval($data['cuenta_id'] ?? 0);
                $montoPagado = floatval($data['monto_pagado'] ?? 0);
                $nota = isset($data['nota']) ? trim($data['nota']) : '';
                $metodo = isset($data['metodo_pago']) ? trim($data['metodo_pago']) : 'Efectivo';
            }
        }
        
        $userId = $this->input->get_request_header('X-User-Id', TRUE) ?: 1;

        if (empty($cuentaId) || empty($montoPagado)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'ID de cuenta y monto del pago son requeridos.']));
        }

        $montoPagado = floatval($montoPagado);
        if ($montoPagado <= 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'El monto del pago debe ser mayor a 0.']));
        }

        $cuenta = $this->db->get_where('cuentas_por_pagar', ['id' => $cuentaId])->row_array();
        if (!$cuenta) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'La cuenta por pagar especificada no existe.']));
        }

        if (floatval($cuenta['saldo_pendiente']) <= 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Esta cuenta por pagar ya ha sido cancelada en su totalidad.']));
        }

        if ($montoPagado > floatval($cuenta['saldo_pendiente'])) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode([
                    'error' => 'El monto ingresado excede el saldo pendiente actual.'
                ]));
        }

        $comprobante = null;
        if (isset($_FILES['comprobante_file']) && !empty($_FILES['comprobante_file']['name'])) {
            $upload_path = FCPATH . 'uploads/comprobantes_pagos/';
            if (!is_dir($upload_path)) {
                mkdir($upload_path, 0777, true);
            }
            
            $config['upload_path'] = $upload_path;
            $config['allowed_types'] = 'gif|jpg|jpeg|png|webp|pdf';
            $config['max_size'] = 10240; // 10MB
            $config['file_name'] = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $_FILES['comprobante_file']['name']);

            $this->load->library('upload', $config);

            if ($this->upload->do_upload('comprobante_file')) {
                $uploadData = $this->upload->data();
                $comprobante = $uploadData['file_name'];
            } else {
                return $this->output
                    ->set_content_type('application/json')
                    ->set_status_header(400)
                    ->set_output(json_encode(['error' => strip_tags($this->upload->display_errors())]));
            }
        }

        $this->db->trans_start();

        $historialData = [
            'cuenta_id' => $cuentaId,
            'monto_pagado' => $montoPagado,
            'fecha_pago' => date('Y-m-d H:i:s'),
            'metodo_pago' => $metodo,
            'nota' => $nota,
            'usuario_id' => $userId,
            'comprobante' => $comprobante
        ];
        $this->db->insert('cuentas_por_pagar_pagos', $historialData);
        $pagoId = $this->db->insert_id();

        $nuevoSaldo = floatval($cuenta['saldo_pendiente']) - $montoPagado;
        $estado = ($nuevoSaldo <= 0) ? 'Pagado' : 'Activo';

        $this->db->where('id', $cuentaId);
        $this->db->update('cuentas_por_pagar', [
            'saldo_pendiente' => $nuevoSaldo,
            'estado' => $estado,
            'fecha_actualizacion' => date('Y-m-d H:i:s')
        ]);

        $this->db->trans_complete();

        if ($this->db->trans_status() === FALSE) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Error al registrar el pago en la base de datos.']));
        }

        $cuentaActualizada = $this->db->get_where('cuentas_por_pagar', ['id' => $cuentaId])->row_array();

        return $this->output
            ->set_status_header(201)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'message' => 'Abono registrado con éxito.',
                'pago_id' => $pagoId,
                'saldo_pendiente' => floatval($cuentaActualizada['saldo_pendiente']),
                'estado' => $cuentaActualizada['estado']
            ]));
    }

    public function historial_pagos()
    {
        $this->check_permission('Cuentas por Pagar', 'ver');
        $cuentaId = $this->input->get('cuenta_id');
        if (empty($cuentaId)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'El parámetro cuenta_id es obligatorio.']));
        }

        $this->db->select('hp.*, u.nombre as usuario_nombre, ur.nombre as usuario_reversion_nombre');
        $this->db->from('cuentas_por_pagar_pagos hp');
        $this->db->join('vendedores u', 'hp.usuario_id = u.id', 'left');
        $this->db->join('vendedores ur', 'hp.usuario_reversion_id = ur.id', 'left');
        $this->db->where('hp.cuenta_id', $cuentaId);
        $this->db->order_by('hp.fecha_pago', 'DESC');
        $this->db->order_by('hp.id', 'DESC');
        $query = $this->db->get();

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($query->result_array()));
    }

    /**
     * Revierte un pago/abono registrado por error en Cuentas por Pagar.
     * Marca el pago como 'Revertido' (auditoría), devuelve el monto al saldo pendiente,
     * reactiva la cuenta por pagar a 'Activo' y vuelve la factura asociada a 'Pendiente'.
     * POST /CuentasPorPagar/revertir_pago
     */
    public function revertir_pago()
    {
        $this->check_permission('Cuentas por Pagar', 'eliminar');
        $data = json_decode(file_get_contents('php://input'), true);

        $pagoId = isset($data['pago_id']) ? intval($data['pago_id']) : intval($this->input->post('pago_id'));
        $motivo = isset($data['motivo']) ? trim((string) $data['motivo']) : trim((string) $this->input->post('motivo'));

        if ($pagoId <= 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'ID de pago inválido.']));
        }

        if (mb_strlen($motivo, 'UTF-8') < 5) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Debe ingresar el motivo de la reversión (mínimo 5 caracteres).']));
        }

        $userId = $this->input->get_request_header('X-User-Id', true);
        if (empty($userId)) {
            $userId = $_SERVER['HTTP_X_USER_ID'] ?? ($_SERVER['HTTP_X_User_Id'] ?? 1);
        }
        $userId = intval($userId);

        $pago = $this->db->get_where('cuentas_por_pagar_pagos', ['id' => $pagoId])->row_array();
        if (!$pago) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'El pago especificado no existe.']));
        }

        if (strcasecmp((string) ($pago['estado'] ?? 'Activo'), 'Revertido') === 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Este pago ya fue revertido anteriormente.']));
        }

        $cuentaId = intval($pago['cuenta_id']);
        $cuenta = $this->db->get_where('cuentas_por_pagar', ['id' => $cuentaId])->row_array();
        if (!$cuenta) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'La cuenta por pagar asociada no existe.']));
        }

        $factura = $this->db->get_where('compras_facturas', ['id' => intval($cuenta['factura_id'])])->row_array();
        if ($factura && strcasecmp((string) ($factura['estado_pago'] ?? ''), 'Anulado') === 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'No se puede revertir un pago de una factura que está anulada.']));
        }

        $montoRevertir = round(floatval($pago['monto_pagado']), 2);
        $saldoActual = round(floatval($cuenta['saldo_pendiente']), 2);
        $montoFactura = $factura ? round(floatval($factura['monto_total']), 2) : ($saldoActual + $montoRevertir);
        $nuevoSaldo = round(min($montoFactura, $saldoActual + $montoRevertir), 2);
        $now = date('Y-m-d H:i:s');

        $this->db->trans_begin();

        // 1. Marcar el abono como Revertido conservando trazabilidad completa
        $this->db->where('id', $pagoId)->update('cuentas_por_pagar_pagos', [
            'estado' => 'Revertido',
            'motivo_reversion' => $motivo,
            'usuario_reversion_id' => $userId > 0 ? $userId : null,
            'fecha_reversion' => $now
        ]);

        // 2. Restaurar saldo pendiente y reactivar la cuenta por pagar
        $nuevoEstadoCuenta = $nuevoSaldo > 0.009 ? 'Activo' : 'Pagado';
        $this->db->where('id', $cuentaId)->update('cuentas_por_pagar', [
            'saldo_pendiente' => $nuevoSaldo,
            'estado' => $nuevoEstadoCuenta,
            'fecha_actualizacion' => $now
        ]);

        // 3. Si la factura había quedado como Pagado, volverla a Pendiente
        if ($factura && $nuevoSaldo > 0.009 && strcasecmp((string) ($factura['estado_pago'] ?? ''), 'Pagado') === 0) {
            $this->db->where('id', intval($factura['id']))->update('compras_facturas', [
                'estado_pago' => 'Pendiente'
            ]);
        }

        if ($this->db->trans_status() === false) {
            $this->db->trans_rollback();
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Error interno al revertir el pago en la base de datos.']));
        }

        $this->db->trans_commit();

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'message' => 'Pago revertido con éxito. El saldo pendiente fue restaurado a Bs ' . number_format($nuevoSaldo, 2) . '.',
                'saldo_pendiente' => $nuevoSaldo,
                'estado' => $nuevoEstadoCuenta
            ]));
    }

    public function pago_general()
    {
        $this->check_permission('Cuentas por Pagar', 'eliminar');
        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data['proveedor_id']) || empty($data['monto_total_pagar'])) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'ID de proveedor y monto total son requeridos.']));
        }

        $proveedorId = intval($data['proveedor_id']);
        $montoTotalPagar = floatval($data['monto_total_pagar']);
        $nota = isset($data['nota']) ? trim($data['nota']) : 'Pago General (Global)';
        $metodo = isset($data['metodo_pago']) ? trim($data['metodo_pago']) : 'Efectivo';
        $userId = $this->input->get_request_header('X-User-Id', TRUE) ?: 1;

        if ($montoTotalPagar <= 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'El monto debe ser mayor a 0.']));
        }

        $this->db->select('cpp.*, cf.nro_comprobante, cf.fecha_factura');
        $this->db->from('cuentas_por_pagar cpp');
        $this->db->join('compras_facturas cf', 'cpp.factura_id = cf.id', 'left');
        $this->db->join('pedidos p', 'cf.pedido_id = p.id', 'left');
        $this->db->where('p.proveedor_id', $proveedorId);
        $this->db->where('cpp.saldo_pendiente >', 0);
        $this->db->where('cpp.estado', 'Activo');
        $this->db->order_by('cf.fecha_factura', 'ASC');
        $this->db->order_by('cpp.id', 'ASC');
        $cuentasPendientes = $this->db->get()->result_array();

        if (empty($cuentasPendientes)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'El proveedor no tiene deudas pendientes.']));
        }

        $deudaTotal = 0;
        foreach ($cuentasPendientes as $c) {
            $deudaTotal += floatval($c['saldo_pendiente']);
        }

        if ($montoTotalPagar > $deudaTotal) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => "El monto ($montoTotalPagar) excede la deuda total ($deudaTotal)."]));
        }

        $this->db->trans_start();

        $montoRestante = $montoTotalPagar;
        $pagosRealizados = [];

        foreach ($cuentasPendientes as $cuenta) {
            if ($montoRestante <= 0) break;

            $saldo = floatval($cuenta['saldo_pendiente']);
            $montoAAbonar = min($saldo, $montoRestante);

            $historialData = [
                'cuenta_id' => $cuenta['id'],
                'monto_pagado' => $montoAAbonar,
                'fecha_pago' => date('Y-m-d H:i:s'),
                'metodo_pago' => $metodo,
                'nota' => $nota,
                'usuario_id' => $userId
            ];
            $this->db->insert('cuentas_por_pagar_pagos', $historialData);
            
            $nuevoSaldo = round(max(0.0, $saldo - $montoAAbonar), 2);
            $estado = ($nuevoSaldo <= 0.009) ? 'Pagado' : 'Activo';

            $this->db->where('id', $cuenta['id']);
            $this->db->update('cuentas_por_pagar', [
                'saldo_pendiente' => $nuevoSaldo,
                'estado' => $estado,
                'fecha_actualizacion' => date('Y-m-d H:i:s')
            ]);

            if ($nuevoSaldo <= 0.009 && !empty($cuenta['factura_id'])) {
                $this->db->where('id', intval($cuenta['factura_id']))->update('compras_facturas', [
                    'estado_pago' => 'Pagado'
                ]);
            }

            $pagosRealizados[] = [
                'cuenta_id' => $cuenta['id'],
                'nro_comprobante' => $cuenta['nro_comprobante'] ?? ('CP #' . $cuenta['id']),
                'monto_abonado' => round($montoAAbonar, 2),
                'nuevo_saldo' => $nuevoSaldo
            ];

            $montoRestante = round($montoRestante - $montoAAbonar, 2);
        }

        $this->db->trans_complete();

        if ($this->db->trans_status() === FALSE) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Error al procesar el pago general.']));
        }

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'message' => 'Pago general aplicado con éxito.',
                'pagos_realizados' => $pagosRealizados
            ]));
    }
}
