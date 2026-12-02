<?php
declare(strict_types=1);

/**
 * ITCS333 A5 — Products CRUD API using PDO and prepared statements.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../src/db.php';

function sendJson(int $status, mixed $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function parseIdParam(): ?int
{
    if (!isset($_GET['id']) || $_GET['id'] === '') {
        return null;
    }

    $raw = (string)$_GET['id'];
    if (!ctype_digit($raw)) {
        return -1; // invalid / non-numeric ID -> maps to 404
    }

    $id = (int)$raw;
    return $id > 0 ? $id : -1;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        sendJson(422, [
            'error'  => 'validation',
            'fields' => ['body' => 'Invalid JSON payload'],
        ]);
    }

    return $decoded;
}

function validateInput(array $input): array
{
    $fields = [];
    $clean  = [];

    // name: required, 1-100 chars
    if (!array_key_exists('name', $input) || !is_string($input['name'])) {
        $fields['name'] = 'required';
    } else {
        $name = trim($input['name']);
        $len  = mb_strlen($name, 'UTF-8');
        if ($len < 1 || $len > 100) {
            $fields['name'] = 'must be between 1 and 100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    // price: required, number >= 0
    if (
        !array_key_exists('price', $input) ||
        $input['price'] === null ||
        $input['price'] === '' ||
        is_bool($input['price']) ||
        !is_numeric($input['price'])
    ) {
        $fields['price'] = 'required and must be a number >= 0';
    } else {
        $price = (float)$input['price'];
        if (is_nan($price) || is_infinite($price) || $price < 0) {
            $fields['price'] = 'must be a number >= 0';
        } else {
            $clean['price'] = $price;
        }
    }

    // stock: optional int >= 0 (default 0)
    if (!array_key_exists('stock', $input) || $input['stock'] === null || $input['stock'] === '') {
        $clean['stock'] = 0;
    } else {
        $stock = filter_var($input['stock'], FILTER_VALIDATE_INT);
        if (is_bool($input['stock']) || $stock === false || $stock < 0) {
            $fields['stock'] = 'must be an integer >= 0';
        } else {
            $clean['stock'] = $stock;
        }
    }

    if (!empty($fields)) {
        sendJson(422, [
            'error'  => 'validation',
            'fields' => $fields,
        ]);
    }

    return $clean;
}

function normalizeProduct(array $row): array
{
    return [
        'id'    => (int)$row['id'],
        'name'  => (string)$row['name'],
        'price' => (float)$row['price'],
        'stock' => (int)$row['stock'],
    ];
}

try {
    $pdo = db();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    switch ($method) {
        case 'GET':
            if (array_key_exists('id', $_GET)) {
                $id = parseIdParam();
                if ($id === null || $id <= 0) {
                    sendJson(404, ['error' => 'not found']);
                }

                $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch();

                if (!$row) {
                    sendJson(404, ['error' => 'not found']);
                }

                sendJson(200, normalizeProduct($row));
            }

            $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id ASC');
            $stmt->execute();
            $rows = $stmt->fetchAll();

            sendJson(200, array_map('normalizeProduct', $rows));

        case 'POST':
            $data  = validateInput(readJsonBody());

            $stmt = $pdo->prepare(
                'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
            );
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
            ]);

            $newId = (int)$pdo->lastInsertId();

            $fetch = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
            $fetch->execute([':id' => $newId]);
            $created = $fetch->fetch();

            if ($created) {
                sendJson(201, normalizeProduct($created));
            }

            sendJson(201, [
                'id'    => $newId,
                'name'  => $data['name'],
                'price' => $data['price'],
                'stock' => $data['stock'],
            ]);

        case 'PUT':
            $id = parseIdParam();
            if ($id === null || $id <= 0) {
                sendJson(404, ['error' => 'not found']);
            }

            $data = validateInput(readJsonBody());

            $check = $pdo->prepare('SELECT id FROM products WHERE id = :id');
            $check->execute([':id' => $id]);
            if (!$check->fetch()) {
                sendJson(404, ['error' => 'not found']);
            }

            $stmt = $pdo->prepare(
                'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
            );
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
                ':id'    => $id,
            ]);

            $fetch = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
            $fetch->execute([':id' => $id]);
            $updated = $fetch->fetch();

            sendJson(200, normalizeProduct($updated));

        case 'DELETE':
            $id = parseIdParam();
            if ($id === null || $id <= 0) {
                sendJson(404, ['error' => 'not found']);
            }

            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);

            if ($stmt->rowCount() === 0) {
                sendJson(404, ['error' => 'not found']);
            }

            sendJson(200, ['deleted' => true]);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            sendJson(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    sendJson(500, ['error' => 'internal server error']);
}