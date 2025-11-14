<?php
header("Content-Type: application/json; charset=UTF-8");
// Настройка обработки ошибок
ini_set('display_errors', 0);
error_reporting(E_ALL);
//ini_set('log_errors', 1);
require_once 'config/Database.php';
require_once 'config/Auth.php';

class ProjectHandler {
    private $conn;
    private $db;
    public function __construct() {
        $this->db = new Database();
        $this->conn = $this->db->getConnection();     
        if (!$this->conn) {
            throw new Exception($this->db->getError());
        }
    }
    // Получение всех проектов
    public function getAllProjects() {
        $query = "SELECT id, name, description, start_date, end_date FROM projects ORDER BY id";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll();
    }
    // Получение проекта по ID
    public function getProjectById($id) {
        $query = "SELECT id, name, description, start_date, end_date FROM projects 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch();
    }
    // Создание проекта
    public function createProject($data) {
        // Валидация
        if (!isset($data['name']) || empty(trim($data['name']))) {
            throw new Exception("Field 'name' is required");
        }
        // Валидация дат
        if (isset($data['start_date']) && !$this->isValidDate($data['start_date'])) {
            throw new Exception("Invalid start_date format. Use YYYY-MM-DD");
        }
        if (isset($data['end_date']) && !$this->isValidDate($data['end_date'])) {
            throw new Exception("Invalid end_date format. Use YYYY-MM-DD");
        }

        $query = "INSERT INTO projects (name, description, start_date, end_date) 
                  VALUES (:name, :description, :start_date, :end_date)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(":name", trim($data['name']));
        $stmt->bindValue(":description", isset($data['description']) ? trim($data['description']) : null);
        $stmt->bindValue(":start_date", isset($data['start_date']) ? $data['start_date'] : null);
        $stmt->bindValue(":end_date", isset($data['end_date']) ? $data['end_date'] : null);

        if (!$stmt->execute()) {
            throw new Exception("Failed to create project");
        }
        
        // Получаем ID созданного проекта
        $newId = $this->conn->lastInsertId();
        
        // Возвращаем полные данные созданного проекта
        return $this->getProjectById($newId);
    }
    // Обновление проекта
    public function updateProject($id, $data) {
        // Проверка существования
        if (!$this->getProjectById($id)) {
            throw new Exception("Project not found");
        }
        // Валидация дат
        if (isset($data['start_date']) && !$this->isValidDate($data['start_date'])) {
            throw new Exception("Invalid start_date format. Use YYYY-MM-DD");
        }
        if (isset($data['end_date']) && !$this->isValidDate($data['end_date'])) {
            throw new Exception("Invalid end_date format. Use YYYY-MM-DD");
        }
        $fields = [];
        $params = [':id' => $id];
        if (isset($data['name'])) {
            $fields[] = "name = :name";
            $params[':name'] = trim($data['name']);
        }
        if (isset($data['description'])) {
            $fields[] = "description = :description";
            $params[':description'] = trim($data['description']);
        }
        if (isset($data['start_date'])) {
            $fields[] = "start_date = :start_date";
            $params[':start_date'] = $data['start_date'];
        }
        if (isset($data['end_date'])) {
            $fields[] = "end_date = :end_date";
            $params[':end_date'] = $data['end_date'];
        }
        if (empty($fields)) {
            throw new Exception("No fields to update");
        }
        $query = "UPDATE projects SET " . implode(', ', $fields) . " WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        if (!$stmt->execute()) {
            throw new Exception("Failed to update project");
        }
        
        // Возвращаем полные данные обновленного проекта
        return $this->getProjectById($id);
    }
    // Удаление проекта
    public function deleteProject($id) {
        // Получаем данные проекта перед удалением (для возврата в ответе)
        $project = $this->getProjectById($id);
        if (!$project) {
            throw new Exception("Project not found");
        }
        
        $query = "DELETE FROM projects WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        if (!$stmt->execute()) {
            throw new Exception("Failed to delete project");
        }
        
        // Возвращаем данные удаленного проекта
        return $project;
    }
    // Валидация даты
    private function isValidDate($date) {
        if (empty($date)) return true;
        $d = DateTime::createFromFormat('Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date;
    }
}
class API {
    private $auth;
    private $projectHandler;
    private $requestMethod;
    private $requestUri;
    public function __construct() {
        $this->auth = new Auth();
        $this->projectHandler = new ProjectHandler();
        $this->requestMethod = $_SERVER['REQUEST_METHOD'];
        $this->requestUri = $_SERVER['REQUEST_URI'];
    }
    // Отправка JSON ответа
    private function sendResponse($data, $statusCode = 200) {
        http_response_code($statusCode);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
    // Получение входных данных
    private function getInputData() {
        $input = file_get_contents("php://input");
        if (empty($input)) {
            return [];
        }
        $data = json_decode($input, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Invalid JSON format");
        }
        return $data;
    }
    // Аутентификация
    private function authenticate() {
        $headers = getallheaders();
        $apiKey = $headers['X-API-Key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? '');
        if (!$this->auth->authenticate($apiKey)) {
            $this->sendResponse([
                'error' => true,
                'message' => 'Unauthorized',
                'details' => $this->auth->getError()
            ], 401);
        }
    }
    // Маршрутизация
    public function processRequest() {
        try {
            // Обработка CORS preflight
            if ($this->requestMethod === 'OPTIONS') {
                $this->sendResponse(['status' => 'success']);
            }
            // Аутентификация для всех endpoints
            $this->authenticate();
            // Парсинг URL
            $path = parse_url($this->requestUri, PHP_URL_PATH);
            $pathSegments = explode('/', $path);
            // Определение entity и id
            $entity = $pathSegments[2] ?? '';
            $id = $pathSegments[3] ?? null;
            // Проверка entity
            if ($entity !== 'projects') {
                $this->sendResponse([
                    'error' => true,
                    'message' => 'Endpoint not found',
                    'available_endpoints' => [
                        'GET /api/projects',
                        'GET /api/projects/{id}',
                        'POST /api/projects',
                        'PUT /api/projects/{id}',
                        'DELETE /api/projects/{id}'
                    ]
                ], 404);
            }
            // Обработка методов
            switch ($this->requestMethod) {
                case 'GET':
                    if ($id) {
                        $this->handleGetProject($id);
                    } else {
                        $this->handleGetAllProjects();
                    }
                    break;
                case 'POST':
                    $this->handleCreateProject();
                    break;
                case 'PUT':
                    if (!$id) {
                        $this->sendResponse([
                            'error' => true,
                            'message' => 'Project ID is required for update'
                        ], 400);
                    }
                    $this->handleUpdateProject($id);
                    break;
                case 'DELETE':
                    if (!$id) {
                        $this->sendResponse([
                            'error' => true,
                            'message' => 'Project ID is required for deletion'
                        ], 400);
                    }
                    $this->handleDeleteProject($id);
                    break;
                default:
                    $this->sendResponse([
                        'error' => true,
                        'message' => 'Method not allowed'
                    ], 405);
                    break;
            }
        } catch (Exception $e) {
            $this->sendResponse([
                'error' => true,
                'message' => 'Internal server error',
                'details' => $e->getMessage()
            ], 500);
        }
    }
    // GET /api/projects
    private function handleGetAllProjects() {
        $projects = $this->projectHandler->getAllProjects();
        $this->sendResponse([
            'success' => true,
            'data' => $projects,
            'count' => count($projects)
        ]);
    }
    // GET /api/projects/{id}
    private function handleGetProject($id) {
        if (!is_numeric($id) || $id <= 0) {
            $this->sendResponse([
                'error' => true,
                'message' => 'Invalid project ID'
            ], 400);
        }
        $project = $this->projectHandler->getProjectById($id);
        if ($project) {
            $this->sendResponse([
                'success' => true,
                'data' => $project
            ]);
        } else {
            $this->sendResponse([
                'error' => true,
                'message' => 'Project not found'
            ], 404);
        }
    }
    // POST /api/projects
    private function handleCreateProject() {
        $data = $this->getInputData();
        
        try {
            $project = $this->projectHandler->createProject($data);
            $this->sendResponse([
                'success' => true,
                'message' => 'Project created successfully',
                'data' => $project
            ], 201);
        } catch (Exception $e) {
            $this->sendResponse([
                'error' => true,
                'message' => $e->getMessage()
            ], 400);
        }
    }
    // PUT /api/projects/{id}
    private function handleUpdateProject($id) {
        if (!is_numeric($id) || $id <= 0) {
            $this->sendResponse([
                'error' => true,
                'message' => 'Invalid project ID'
            ], 400);
        }
        $data = $this->getInputData();      
        try {
            $project = $this->projectHandler->updateProject($id, $data);
            $this->sendResponse([
                'success' => true,
                'message' => 'Project updated successfully',
                'data' => $project
            ]);
        } catch (Exception $e) {
            $this->sendResponse([
                'error' => true,
                'message' => $e->getMessage()
            ], 400);
        }
    }
    // DELETE /api/projects/{id}
    private function handleDeleteProject($id) {
        if (!is_numeric($id) || $id <= 0) {
            $this->sendResponse([
                'error' => true,
                'message' => 'Invalid project ID'
            ], 400);
        }

        try {
            $project = $this->projectHandler->deleteProject($id);
            $this->sendResponse([
                'success' => true,
                'message' => 'Project deleted successfully',
                'data' => $project
            ]);
        } catch (Exception $e) {
            $this->sendResponse([
                'error' => true,
                'message' => $e->getMessage()
            ], 400);
        }
    }
}
$api = new API();
$api->processRequest();
?>