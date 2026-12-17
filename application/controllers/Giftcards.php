<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'core/MY_Controller.php';

/**
 * Controlador API REST para el módulo de Gift Cards en SISVEN.
 * Sigue los estándares PSR-12.
 */
class Giftcards extends MY_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->database();
        $this->load->model('Giftcard_model');
    }

    /**
     * Obtiene el ID del usuario autenticado desde las cabeceras HTTP.
     *
     * @return int
     */
    private function getAuthenticatedUserId(): int
    {
        $userId = $this->input->get_request_header('X-User-Id', true);
        if (empty($userId)) {
            $userId = $_SERVER['HTTP_X_USER_ID'] ?? ($_SERVER['HTTP_X_User_Id'] ?? '');
        }

        return intval($userId);
    }

    /**
     * Verifica que exista una sesión de usuario válida en los headers de la petición.
     *
     * @return int ID del usuario autenticado
     */
    private function requireAuthenticatedUser(): int
    {
        $userId = $this->getAuthenticatedUserId();
        if ($userId <= 0) {
            $this->output
                ->set_status_header(401)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Sesión no válida. Faltan credenciales de usuario.']))
                ->_display();
            exit();
        }

        return $userId;
    }

    /**
     * Lista las Gift Cards con filtros, búsqueda, paginación y métricas.
     * GET /giftcards?q=&estado=&page=1&limit=25
     */
    public function index()
    {
        $this->check_permission('Giftcard', 'ver');

        $filters = [
            'q' => $this->input->get('q'),
            'estado' => $this->input->get('estado'),
            'page' => $this->input->get('page') ?: 1,
            'limit' => $this->input->get('limit') ?: 25,
        ];

        $result = $this->Giftcard_model->getGiftcards($filters);

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($result));
    }

    /**
     * Genera 1 o un lote de Gift Cards únicas (GC-XXXX-XXXX) en estado Inactiva y saldo 0.00.
     * POST /giftcards/generar
     */
    public function generar()
    {
        $this->check_permission('Giftcard', 'crear');
        $userId = $this->requireAuthenticatedUser();
        $data = json_decode(file_get_contents('php://input'), true);

        if (!is_array($data)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Formato de solicitud inválido.']));
        }

        $quantity = isset($data['cantidad']) ? intval($data['cantidad']) : 1;
        $notes = isset($data['observaciones']) ? trim((string) $data['observaciones']) : null;

        if ($quantity < 1 || $quantity > 1000) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'La cantidad debe ser un número entre 1 y 1000.']));
        }

        try {
            $createdCards = $this->Giftcard_model->generar_lote_giftcards($quantity, $userId, $notes);

            return $this->output
                ->set_status_header(201)
                ->set_content_type('application/json')
                ->set_output(json_encode([
                    'message' => count($createdCards) === 1
                        ? 'Gift Card generada con éxito en estado Inactiva.'
                        : count($createdCards) . ' Gift Cards generadas con éxito en estado Inactiva.',
                    'data' => $createdCards,
                ]));
        } catch (InvalidArgumentException $e) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        } catch (Exception $e) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Obtiene el detalle de una Gift Card y su estado de cuenta (movimientos).
     * GET /giftcards/movimientos/{id}
     */
    public function movimientos($id = null)
    {
        $this->check_permission('Giftcard', 'ver');
        $giftCardId = intval($id);

        if ($giftCardId <= 0) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'ID de Gift Card no válido.']));
        }

        $card = $this->Giftcard_model->getById($giftCardId);
        if (!$card) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Gift Card no encontrada.']));
        }

        $movements = $this->Giftcard_model->getMovementsByCard($giftCardId);

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'card' => $card,
                'movements' => $movements,
            ]));
    }

    /**
     * Registra un movimiento de ingreso (carga inicial/recarga) o egreso (pago de factura).
     * POST /giftcards/movimiento
     */
    public function movimiento()
    {
        $this->check_permission('Giftcard', 'editar');
        $userId = $this->requireAuthenticatedUser();
        $data = json_decode(file_get_contents('php://input'), true);

        if (!is_array($data)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Formato de solicitud inválido.']));
        }

        $data['usuario_id'] = $userId;

        try {
            $result = $this->Giftcard_model->registerMovement($data);

            return $this->output
                ->set_status_header(200)
                ->set_content_type('application/json')
                ->set_output(json_encode([
                    'message' => 'Movimiento registrado con éxito.',
                    'card' => $result['card'],
                    'movements' => $result['movements'],
                ]));
        } catch (InvalidArgumentException $e) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        } catch (Exception $e) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Cambia el estado de una Gift Card (Inactiva, Activa, Anulada).
     * POST /giftcards/cambiar_estado/{id}
     */
    public function cambiar_estado($id = null)
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $newStatus = isset($data['estado']) ? trim((string) $data['estado']) : '';
        $requiredAction = ($newStatus === 'Anulada') ? 'eliminar' : 'editar';
        $this->check_permission('Giftcard', $requiredAction);

        $giftCardId = intval($id);

        if ($giftCardId <= 0 || $newStatus === '') {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'ID de tarjeta y nuevo estado son obligatorios.']));
        }

        try {
            $updatedCard = $this->Giftcard_model->updateStatus($giftCardId, $newStatus);

            return $this->output
                ->set_status_header(200)
                ->set_content_type('application/json')
                ->set_output(json_encode([
                    'message' => 'Estado actualizado correctamente a ' . $newStatus . '.',
                    'card' => $updatedCard,
                ]));
        } catch (InvalidArgumentException $e) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        } catch (Exception $e) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Valida que el usuario tenga permiso en al menos uno de los módulos indicados.
     *
     * @param array  $moduleNames
     * @param string $action
     */
    private function checkAnyPermission(array $moduleNames, string $action = 'ver'): void
    {
        $userId = $this->getAuthenticatedUserId();
        $rolId = $this->input->get_request_header('X-Rol-Id', true);
        if (empty($rolId)) {
            $rolId = $_SERVER['HTTP_X_ROL_ID'] ?? ($_SERVER['HTTP_X_Rol_Id'] ?? '');
        }

        if ($userId <= 0 || empty($rolId)) {
            $this->output
                ->set_status_header(401)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Sesión no válida. Faltan credenciales de usuario.']))
                ->_display();
            exit();
        }

        $permissions = $this->get_effective_permissions($userId, $rolId, 'SISVEN');
        foreach ($permissions as $perm) {
            foreach ($moduleNames as $modName) {
                if (strcasecmp($perm['nombre_modulo'], $modName) === 0 && intval($perm[$action] ?? 0) === 1) {
                    return;
                }
            }
        }

        $this->output
            ->set_status_header(403)
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'error' => "Acceso Denegado. No tienes permisos para '$action' en este módulo."
            ]))
            ->_display();
        exit();
    }

    /**
     * Busca una Gift Card exacta por su código (GC-XXXX-XXXX) para recarga en caja.
     * GET /giftcards/buscar_por_codigo?codigo=GC-XXXX-XXXX
     */
    public function buscar_por_codigo()
    {
        $this->checkAnyPermission(['Recarga Giftcard', 'Giftcard', 'Ventas', 'Cuentas por Cobrar', 'Cobros de Crédito'], 'ver');
        $code = trim((string) $this->input->get('codigo'));

        if ($code === '') {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Debe ingresar o escanear un código de Gift Card.']));
        }

        $card = $this->Giftcard_model->getByCode($code);
        if (!$card) {
            return $this->output
                ->set_status_header(404)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'No se encontró ninguna Gift Card con el código "' . strtoupper($code) . '".']));
        }

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode(['card' => $card]));
    }

    /**
     * Procesa una recarga de Gift Card en caja (registra venta para cierre de caja + ingreso en Gift Card).
     * POST /giftcards/recargar
     */
    public function recargar()
    {
        $this->checkAnyPermission(['Recarga Giftcard', 'Giftcard'], 'crear');
        $userId = $this->requireAuthenticatedUser();
        $data = json_decode(file_get_contents('php://input'), true);

        if (!is_array($data)) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => 'Formato de solicitud inválido.']));
        }

        $activeBranch = $this->input->get_request_header('X-Active-Branch', true);
        if (empty($activeBranch)) {
            $activeBranch = $_SERVER['HTTP_X_ACTIVE_BRANCH'] ?? ($data['idneg'] ?? 1);
        }

        $data['usuario_id'] = $userId;
        $data['idneg'] = intval($activeBranch) > 0 ? intval($activeBranch) : 1;

        try {
            $receiptData = $this->Giftcard_model->processRechargeSale($data);

            return $this->output
                ->set_status_header(201)
                ->set_content_type('application/json')
                ->set_output(json_encode([
                    'message' => 'Recarga de Gift Card registrada y sumada a caja con éxito.',
                    'recibo' => $receiptData,
                ]));
        } catch (InvalidArgumentException $e) {
            return $this->output
                ->set_status_header(400)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        } catch (Exception $e) {
            return $this->output
                ->set_status_header(500)
                ->set_content_type('application/json')
                ->set_output(json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Lista las recargas de Gift Cards realizadas hoy por el cajero autenticado.
     * GET /giftcards/recargas_hoy
     */
    public function recargas_hoy()
    {
        $this->checkAnyPermission(['Recarga Giftcard', 'Giftcard'], 'ver');
        $userId = $this->requireAuthenticatedUser();
        $rows = $this->Giftcard_model->getTodayRecharges($userId);

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($rows));
    }

    /**
     * Lista los vendedores activos para asignar quién realizó la venta/recarga de la Gift Card.
     * GET /giftcards/vendedores_activos
     */
    public function vendedores_activos()
    {
        $this->checkAnyPermission(['Recarga Giftcard', 'Giftcard'], 'ver');

        $sellers = $this->db
            ->select('id, nombre, email, rol')
            ->from('vendedores')
            ->where('LOWER(TRIM(estado))', 'activo')
            ->order_by('nombre', 'ASC')
            ->get()
            ->result_array();

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($sellers));
    }

    /**
     * Busca clientes activos para asociarlos a una Gift Card o movimiento.
     * GET /giftcards/buscar_clientes?q=
     */
    public function buscar_clientes()
    {
        $this->checkAnyPermission(['Recarga Giftcard', 'Giftcard'], 'ver');
        $q = trim((string) $this->input->get('q'));

        $this->db->select('id, nombre, nit, telefono');
        $this->db->from('clientes');
        if ($q !== '') {
            $escaped = $this->db->escape_like_str($q);
            $this->db->group_start();
            $this->db->like('nombre', $escaped, 'both', false);
            $this->db->or_like('nit', $escaped, 'both', false);
            $this->db->or_like('telefono', $escaped, 'both', false);
            $this->db->group_end();
        }
        $this->db->order_by('nombre', 'ASC');
        $this->db->limit(20);

        $clients = $this->db->get()->result_array();

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($clients));
    }

    /**
     * Busca ventas/facturas recientes para relacionarlas en un egreso con Gift Card.
     * GET /giftcards/buscar_ventas?q=
     */
    public function buscar_ventas()
    {
        $this->check_permission('Giftcard', 'ver');
        $q = trim((string) $this->input->get('q'));

        $this->db->select('id, idventa, cliente, total, fecha');
        $this->db->from('ventas');
        if ($q !== '') {
            $escaped = $this->db->escape_like_str($q);
            $this->db->group_start();
            $this->db->like('idventa', $escaped, 'both', false);
            $this->db->or_like('cliente', $escaped, 'both', false);
            if (is_numeric($q)) {
                $this->db->or_where('id', intval($q));
            }
            $this->db->group_end();
        }
        $this->db->order_by('id', 'DESC');
        $this->db->limit(20);

        $sales = $this->db->get()->result_array();

        return $this->output
            ->set_status_header(200)
            ->set_content_type('application/json')
            ->set_output(json_encode($sales));
    }
}
