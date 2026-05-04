<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/includes/db.php';

const CLIENT_CATEGORIES = ['VIP', 'Frequente', 'Novo', 'Tratamento Intensivo'];
const APPOINTMENT_STATUSES = ['Agendado', 'Concluído', 'Cancelado'];
const FINANCE_CATEGORIES = ['Conta de Água', 'Conta de Energia', 'Conta de Internet', 'Compra de Produto', 'Prestação de Serviço', 'Venda de Produto', 'Outros', 'Aluguel'];
const FINANCE_EXPENSE_TYPES = ['Fixa', 'Variável'];
const FINANCE_PAYMENT_METHODS = ['Dinheiro', 'Pix', 'Cartão de Débito', 'Cartão de Crédito', 'Transferência', 'Boleto', 'Outro'];
const APPOINTMENT_PERMANENT_LIMIT = 36;

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function nullable_string(?string $value): ?string
{
    $clean = trim((string) $value);
    return $clean === '' ? null : $clean;
}

function as_int(mixed $value): int
{
    return max(0, (int) $value);
}

function money(float $value): string
{
    return 'R$ ' . number_format($value, 2, ',', '.');
}

function append_warning(?string $current, string $extra): string
{
    if ($current === null || trim($current) === '') {
        return $extra;
    }

    return $current . ' ' . $extra;
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);

    return $flash;
}

function redirect_to(array $params = []): never
{
    $query = http_build_query($params);
    header('Location: index.php' . ($query === '' ? '' : '?' . $query));
    exit;
}

function fetch_one(PDO $db, string $sql, array $params = []): ?array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetch();

    return is_array($data) ? $data : null;
}

function fetch_all(PDO $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll();

    return is_array($data) ? $data : [];
}

function fetch_scalar(PDO $db, string $sql, array $params = []): mixed
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function sanitize_query_params(array $params, array $allowedKeys): array
{
    $safe = [];
    foreach ($allowedKeys as $key) {
        if (!array_key_exists($key, $params)) {
            continue;
        }

        $value = $params[$key];
        if ($value === null) {
            continue;
        }

        $stringValue = trim((string) $value);
        if ($stringValue === '') {
            continue;
        }
        $safe[$key] = $stringValue;
    }

    return $safe;
}

function parse_return_query(?string $queryString, array $allowedKeys): array
{
    if ($queryString === null || trim($queryString) === '') {
        return [];
    }

    $parsed = [];
    parse_str($queryString, $parsed);
    if (!is_array($parsed)) {
        return [];
    }

    return sanitize_query_params($parsed, $allowedKeys);
}

function pagination_window(int $currentPage, int $totalPages, int $radius = 2): array
{
    $totalPages = max(1, $totalPages);
    $currentPage = min(max(1, $currentPage), $totalPages);

    $start = max(1, $currentPage - $radius);
    $end = min($totalPages, $currentPage + $radius);

    if ($start > 1) {
        $start = max(1, $end - ($radius * 2));
    }
    if ($end < $totalPages) {
        $end = min($totalPages, $start + ($radius * 2));
    }

    return range($start, $end);
}

function has_table(PDO $db, string $table): bool
{
    $count = (int) (fetch_scalar(
        $db,
        'SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?',
        [$table]
    ) ?: 0);

    return $count > 0;
}

function has_column(PDO $db, string $table, string $column): bool
{
    $count = (int) (fetch_scalar(
        $db,
        'SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?',
        [$table, $column]
    ) ?: 0);

    return $count > 0;
}

function has_table_constraint(PDO $db, string $table, string $constraintName): bool
{
    $count = (int) (fetch_scalar(
        $db,
        'SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND CONSTRAINT_NAME = ?',
        [$table, $constraintName]
    ) ?: 0);

    return $count > 0;
}

function ensure_finance_client_link(PDO $db): bool
{
    if (!has_column($db, 'financeiro', 'client_id')) {
        $db->exec('ALTER TABLE financeiro ADD COLUMN client_id INT NULL AFTER produto_id');
    }

    if (!has_table_constraint($db, 'financeiro', 'fk_financeiro_client')) {
        $db->exec('ALTER TABLE financeiro ADD CONSTRAINT fk_financeiro_client FOREIGN KEY (client_id) REFERENCES clientes(id)');
    }

    return has_column($db, 'financeiro', 'client_id');
}

function ensure_treatment_note_photos(PDO $db): bool
{
    if (!has_column($db, 'historico_tratamentos', 'fotos')) {
        $db->exec('ALTER TABLE historico_tratamentos ADD COLUMN fotos JSON NULL AFTER anotacao');
    }

    return has_column($db, 'historico_tratamentos', 'fotos');
}

function ensure_appointment_services_table(PDO $db): bool
{
    if (!has_table($db, 'agendamento_servicos')) {
        $db->exec(
            'CREATE TABLE agendamento_servicos (
                agendamento_id INT NOT NULL,
                servico_id INT NOT NULL,
                ordem INT NOT NULL DEFAULT 0,
                PRIMARY KEY (agendamento_id, servico_id),
                CONSTRAINT fk_agendamento_servicos_agendamento FOREIGN KEY (agendamento_id) REFERENCES agendamentos(id) ON DELETE CASCADE,
                CONSTRAINT fk_agendamento_servicos_servico FOREIGN KEY (servico_id) REFERENCES servicos(id) ON DELETE CASCADE
            )'
        );
    }

    $db->exec(
        'INSERT INTO agendamento_servicos (agendamento_id, servico_id, ordem)
         SELECT a.id, a.servico_id, 0
         FROM agendamentos a
         LEFT JOIN agendamento_servicos aps
           ON aps.agendamento_id = a.id AND aps.servico_id = a.servico_id
         WHERE a.servico_id IS NOT NULL
           AND aps.agendamento_id IS NULL'
    );

    return has_table($db, 'agendamento_servicos');
}

function normalize_int_list(mixed $rawList, int $fallback = 0): array
{
    $items = [];
    if (is_array($rawList)) {
        foreach ($rawList as $item) {
            $value = as_int($item);
            if ($value > 0) {
                $items[] = $value;
            }
        }
    }

    if ($items === [] && $fallback > 0) {
        $items[] = $fallback;
    }

    return array_values(array_unique($items));
}

function ensure_product_brand(PDO $db): bool
{
    if (!has_column($db, 'produtos', 'marca')) {
        $db->exec('ALTER TABLE produtos ADD COLUMN marca VARCHAR(120) NULL AFTER nome');
    }

    return has_column($db, 'produtos', 'marca');
}

function ensure_finance_extended_fields(PDO $db): array
{
    if (!has_column($db, 'financeiro', 'despesa_tipo')) {
        $db->exec("ALTER TABLE financeiro ADD COLUMN despesa_tipo ENUM('Fixa', 'Variável') NULL AFTER categoria");
    }

    if (!has_column($db, 'financeiro', 'quantidade_produto')) {
        $db->exec('ALTER TABLE financeiro ADD COLUMN quantidade_produto INT NULL AFTER produto_id');
    }

    if (!has_column($db, 'financeiro', 'metodo_pagamento')) {
        $db->exec("ALTER TABLE financeiro ADD COLUMN metodo_pagamento ENUM('Dinheiro', 'Pix', 'Cartão de Débito', 'Cartão de Crédito', 'Transferência', 'Boleto', 'Outro') NULL AFTER valor");
    }

    return [
        'despesa_tipo' => has_column($db, 'financeiro', 'despesa_tipo'),
        'quantidade_produto' => has_column($db, 'financeiro', 'quantidade_produto'),
        'metodo_pagamento' => has_column($db, 'financeiro', 'metodo_pagamento'),
    ];
}

function ensure_finance_category_enum(PDO $db): bool
{
    $columnType = (string) (fetch_scalar(
        $db,
        'SELECT COLUMN_TYPE
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?',
        ['financeiro', 'categoria']
    ) ?? '');

    $allPresent = true;
    foreach (FINANCE_CATEGORIES as $category) {
        if (strpos($columnType, $category) === false) {
            $allPresent = false;
            break;
        }
    }

    if ($allPresent) {
        return true;
    }

    $escapedValues = array_map(
        static fn(string $item): string => "'" . str_replace("'", "''", $item) . "'",
        FINANCE_CATEGORIES
    );

    $db->exec('ALTER TABLE financeiro MODIFY COLUMN categoria ENUM(' . implode(', ', $escapedValues) . ') NOT NULL');
    return true;
}

function finance_stock_delta(string $tipo, int $productId, int $quantity): int
{
    if ($productId <= 0 || $quantity <= 0) {
        return 0;
    }

    if ($tipo === 'Receita') {
        return -$quantity;
    }

    if ($tipo === 'Despesa') {
        return $quantity;
    }

    return 0;
}

function apply_product_stock_delta(PDO $db, int $productId, int $delta): void
{
    if ($productId <= 0 || $delta === 0) {
        return;
    }

    if ($delta < 0) {
        $stmt = $db->prepare('UPDATE produtos SET estoque = estoque + ? WHERE id = ? AND estoque + ? >= 0');
        $stmt->execute([$delta, $productId, $delta]);
        if ($stmt->rowCount() < 1) {
            throw new RuntimeException('Estoque insuficiente para registrar saida do produto selecionado.');
        }
        return;
    }

    $stmt = $db->prepare('UPDATE produtos SET estoque = estoque + :delta WHERE id = :id');
    $stmt->execute([':delta' => $delta, ':id' => $productId]);
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('Produto informado para movimentacao de estoque nao foi encontrado.');
    }
}

function create_image_from_mime(string $path, string $mimeType): mixed
{
    return match ($mimeType) {
        'image/jpeg' => imagecreatefromjpeg($path),
        'image/png' => imagecreatefrompng($path),
        'image/webp' => imagecreatefromwebp($path),
        default => false,
    };
}

function save_resized_jpeg(mixed $source, string $targetPath): bool
{
    if (!is_resource($source) && !is_object($source)) {
        return false;
    }

    $srcWidth = imagesx($source);
    $srcHeight = imagesy($source);
    $side = min($srcWidth, $srcHeight);

    $srcX = (int) floor(($srcWidth - $side) / 2);
    $srcY = (int) floor(($srcHeight - $side) / 2);

    $finalSize = 960;
    $canvas = imagecreatetruecolor($finalSize, $finalSize);
    if (!is_resource($canvas) && !is_object($canvas)) {
        return false;
    }

    $white = imagecolorallocate($canvas, 255, 255, 255);
    imagefill($canvas, 0, 0, $white);

    imagecopyresampled(
        $canvas,
        $source,
        0,
        0,
        $srcX,
        $srcY,
        $finalSize,
        $finalSize,
        $side,
        $side
    );

    $saved = imagejpeg($canvas, $targetPath, 84);
    imagedestroy($canvas);

    return $saved;
}

function save_resized_jpeg_fit(mixed $source, string $targetPath, int $maxWidth = 1600, int $maxHeight = 1600): bool
{
    if (!is_resource($source) && !is_object($source)) {
        return false;
    }

    $srcWidth = imagesx($source);
    $srcHeight = imagesy($source);
    if ($srcWidth <= 0 || $srcHeight <= 0) {
        return false;
    }

    $scale = min($maxWidth / $srcWidth, $maxHeight / $srcHeight, 1);
    $dstWidth = max(1, (int) round($srcWidth * $scale));
    $dstHeight = max(1, (int) round($srcHeight * $scale));

    $canvas = imagecreatetruecolor($dstWidth, $dstHeight);
    if (!is_resource($canvas) && !is_object($canvas)) {
        return false;
    }

    $white = imagecolorallocate($canvas, 255, 255, 255);
    imagefill($canvas, 0, 0, $white);

    imagecopyresampled(
        $canvas,
        $source,
        0,
        0,
        0,
        0,
        $dstWidth,
        $dstHeight,
        $srcWidth,
        $srcHeight
    );

    $saved = imagejpeg($canvas, $targetPath, 84);
    imagedestroy($canvas);

    return $saved;
}

function delete_client_photo(?string $photoPath): void
{
    if ($photoPath === null || $photoPath === '') {
        return;
    }

    $normalized = str_replace('\\', '/', $photoPath);
    if (!str_starts_with($normalized, 'uploads/clientes/')) {
        return;
    }

    $fullPath = __DIR__ . '/' . $normalized;
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function delete_treatment_photo(?string $photoPath): void
{
    if ($photoPath === null || $photoPath === '') {
        return;
    }

    $normalized = str_replace('\\', '/', $photoPath);
    if (!str_starts_with($normalized, 'uploads/tratamentos/')) {
        return;
    }

    $fullPath = __DIR__ . '/' . $normalized;
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function process_client_photo_upload(?array $file, ?string $currentPhoto = null): ?string
{
    if ($file === null || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return $currentPhoto;
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Falha no upload da foto do cliente.');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Arquivo de foto invalido.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 3 * 1024 * 1024) {
        throw new RuntimeException('Foto deve ter ate 3MB.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? (string) finfo_file($finfo, $tmpName) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowed = ['image/jpeg', 'image/png', 'image/webp'];

    if (!in_array($mimeType, $allowed, true)) {
        throw new RuntimeException('Formato de foto invalido. Use JPG, PNG ou WEBP.');
    }

    $targetDir = __DIR__ . '/uploads/clientes';
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Nao foi possivel criar pasta de uploads.');
    }

    $filename = 'cliente_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $targetPath = $targetDir . '/' . $filename;

    if (!function_exists('imagecreatetruecolor')) {
        if (!move_uploaded_file($tmpName, $targetPath)) {
            throw new RuntimeException('Nao foi possivel salvar a foto enviada.');
        }
    } else {
        $gdImage = create_image_from_mime($tmpName, $mimeType);
        if (!is_resource($gdImage) && !is_object($gdImage)) {
            throw new RuntimeException('Nao foi possivel processar a foto enviada.');
        }

        if (!save_resized_jpeg($gdImage, $targetPath)) {
            imagedestroy($gdImage);
            throw new RuntimeException('Nao foi possivel compactar a foto enviada.');
        }
        imagedestroy($gdImage);
    }

    delete_client_photo($currentPhoto);

    return 'uploads/clientes/' . $filename;
}

function process_treatment_photo_upload(?array $file): ?string
{
    if ($file === null || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Falha no upload da foto da anotacao.');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Arquivo de foto da anotacao invalido.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 4 * 1024 * 1024) {
        throw new RuntimeException('Foto da anotacao deve ter ate 4MB.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? (string) finfo_file($finfo, $tmpName) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (!array_key_exists($mimeType, $allowed)) {
        throw new RuntimeException('Formato da foto da anotacao invalido. Use JPG, PNG ou WEBP.');
    }

    $targetDir = __DIR__ . '/uploads/tratamentos';
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Nao foi possivel criar pasta de uploads de tratamento.');
    }

    if (!function_exists('imagecreatetruecolor')) {
        $extension = $allowed[$mimeType];
        $filename = 'tratamento_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        $targetPath = $targetDir . '/' . $filename;
        if (!move_uploaded_file($tmpName, $targetPath)) {
            throw new RuntimeException('Nao foi possivel salvar a foto enviada.');
        }

        return 'uploads/tratamentos/' . $filename;
    }

    $filename = 'tratamento_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $targetPath = $targetDir . '/' . $filename;

    $gdImage = create_image_from_mime($tmpName, $mimeType);
    if (!is_resource($gdImage) && !is_object($gdImage)) {
        throw new RuntimeException('Nao foi possivel processar a foto da anotacao.');
    }

    if (!save_resized_jpeg_fit($gdImage, $targetPath)) {
        imagedestroy($gdImage);
        throw new RuntimeException('Nao foi possivel compactar a foto da anotacao.');
    }
    imagedestroy($gdImage);

    return 'uploads/tratamentos/' . $filename;
}

function parse_treatment_note_photos(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }

    $photos = [];
    foreach ($decoded as $item) {
        $value = trim((string) $item);
        if ($value !== '') {
            $photos[] = $value;
        }
    }

    return $photos;
}

$db = null;
$dbError = null;
$schemaWarning = null;
$financeSupportsClientLink = false;
$treatmentNoteSupportsPhotos = false;
$productSupportsBrand = false;
$financeSupportsExpenseType = false;
$financeSupportsProductQuantity = false;
$financeSupportsPaymentMethod = false;
$appointmentSupportsMultipleServices = false;

try {
    $db = get_db_connection();
    if ($db instanceof PDO) {
        try {
            $financeSupportsClientLink = ensure_finance_client_link($db);
        } catch (Throwable $exception) {
            $financeSupportsClientLink = has_column($db, 'financeiro', 'client_id');
            if (!$financeSupportsClientLink) {
                $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel habilitar vinculo financeiro por cliente automaticamente. Execute o SQL atualizado.');
            }
        }

        try {
            $treatmentNoteSupportsPhotos = ensure_treatment_note_photos($db);
        } catch (Throwable $exception) {
            $treatmentNoteSupportsPhotos = has_column($db, 'historico_tratamentos', 'fotos');
            if (!$treatmentNoteSupportsPhotos) {
                $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel habilitar fotos em anotacoes de tratamento automaticamente.');
            }
        }

        try {
            $productSupportsBrand = ensure_product_brand($db);
        } catch (Throwable $exception) {
            $productSupportsBrand = has_column($db, 'produtos', 'marca');
            if (!$productSupportsBrand) {
                $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel habilitar o campo marca para produtos automaticamente.');
            }
        }

        try {
            $appointmentSupportsMultipleServices = ensure_appointment_services_table($db);
        } catch (Throwable $exception) {
            $appointmentSupportsMultipleServices = has_table($db, 'agendamento_servicos');
            if (!$appointmentSupportsMultipleServices) {
                $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel habilitar multiplos servicos por agendamento automaticamente.');
            }
        }

        try {
            $financeColumns = ensure_finance_extended_fields($db);
            $financeSupportsExpenseType = (bool) ($financeColumns['despesa_tipo'] ?? false);
            $financeSupportsProductQuantity = (bool) ($financeColumns['quantidade_produto'] ?? false);
            $financeSupportsPaymentMethod = (bool) ($financeColumns['metodo_pagamento'] ?? false);
        } catch (Throwable $exception) {
            $financeSupportsExpenseType = has_column($db, 'financeiro', 'despesa_tipo');
            $financeSupportsProductQuantity = has_column($db, 'financeiro', 'quantidade_produto');
            $financeSupportsPaymentMethod = has_column($db, 'financeiro', 'metodo_pagamento');
            if (!$financeSupportsExpenseType || !$financeSupportsProductQuantity || !$financeSupportsPaymentMethod) {
                $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel habilitar os novos campos do modulo financeiro automaticamente.');
            }
        }

        try {
            ensure_finance_category_enum($db);
        } catch (Throwable $exception) {
            $schemaWarning = append_warning($schemaWarning, 'Nao foi possivel atualizar automaticamente as categorias do financeiro. Execute o script SQL incremental.');
        }

        if (!$financeSupportsClientLink) {
            $financeSupportsExpenseType = false;
            $financeSupportsProductQuantity = false;
        }
    }
} catch (Throwable $exception) {
    $dbError = 'Nao foi possivel conectar ao MariaDB. Verifique credenciais em includes/db.php ou variaveis ERP_DB_*.';
}

$allowedPages = ['dashboard', 'clients', 'products', 'services', 'appointments', 'finance', 'reports'];
$page = $_GET['page'] ?? 'dashboard';
$page = in_array($page, $allowedPages, true) ? $page : 'dashboard';

$viewClientId = as_int($_GET['view'] ?? 0);
$editProductId = as_int($_GET['edit_product'] ?? 0);
$editServiceId = as_int($_GET['edit_service'] ?? 0);
$editAppointmentId = as_int($_GET['edit_appointment'] ?? 0);
$editFinanceId = as_int($_GET['edit_finance'] ?? 0);

$reportFrom = nullable_string($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
$reportTo = nullable_string($_GET['to'] ?? date('Y-m-t')) ?? date('Y-m-t');
$reportType = nullable_string($_GET['tipo'] ?? null);
$reportCategory = nullable_string($_GET['categoria'] ?? null);
$reportExport = nullable_string($_GET['export'] ?? null);

$clientSearch = nullable_string($_GET['client_q'] ?? null) ?? '';
$clientPage = max(1, as_int($_GET['client_page'] ?? 1));
$clientsPerPage = 8;

$productsPage = max(1, as_int($_GET['products_page'] ?? 1));
$productsPerPage = 10;

$servicesPage = max(1, as_int($_GET['services_page'] ?? 1));
$servicesPerPage = 10;

$financeSearch = nullable_string($_GET['finance_q'] ?? null) ?? '';
$financeType = nullable_string($_GET['finance_type'] ?? null);
if ($financeType !== null && !in_array($financeType, ['Receita', 'Despesa'], true)) {
    $financeType = null;
}
$financePage = max(1, as_int($_GET['finance_page'] ?? 1));
$financePerPage = 10;

$reportSearch = nullable_string($_GET['report_q'] ?? null) ?? '';
$reportPage = max(1, as_int($_GET['report_page'] ?? 1));
$reportsPerPage = 12;

$appointmentPage = max(1, as_int($_GET['appointment_page'] ?? 1));
$appointmentsPerPage = 10;

$clientReturnAllowed = ['page', 'client_q', 'client_page', 'view'];
$appointmentReturnAllowed = ['page', 'appointment_month', 'appointment_day', 'appointment_view', 'appointment_week', 'appointment_page', 'edit_appointment'];
$productReturnAllowed = ['page', 'products_page', 'edit_product'];
$serviceReturnAllowed = ['page', 'services_page', 'edit_service'];
$financeReturnAllowed = ['page', 'finance_q', 'finance_type', 'finance_page', 'edit_finance'];
$clientListParams = [
    'page' => 'clients',
];
if ($clientSearch !== '') {
    $clientListParams['client_q'] = $clientSearch;
}
if ($clientPage > 1) {
    $clientListParams['client_page'] = (string) $clientPage;
}

$clientReturnQuery = http_build_query($clientListParams);

$appointmentMonth = nullable_string($_GET['appointment_month'] ?? date('Y-m')) ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $appointmentMonth)) {
    $appointmentMonth = date('Y-m');
}

$appointmentDay = nullable_string($_GET['appointment_day'] ?? null);
if ($appointmentDay !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDay)) {
    $appointmentDay = null;
}

$appointmentView = nullable_string($_GET['appointment_view'] ?? 'month') ?? 'month';
if (!in_array($appointmentView, ['month', 'week'], true)) {
    $appointmentView = 'month';
}

$appointmentWeek = nullable_string($_GET['appointment_week'] ?? null);
if ($appointmentWeek !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentWeek)) {
    $appointmentWeek = null;
}
if ($appointmentWeek === null) {
    $appointmentWeek = $appointmentDay ?? ($appointmentMonth . '-01');
}

$appointmentListParams = [
    'page' => 'appointments',
    'appointment_month' => $appointmentMonth,
    'appointment_view' => $appointmentView,
];
if ($appointmentView === 'week') {
    $appointmentListParams['appointment_week'] = $appointmentWeek;
}
if ($appointmentDay !== null) {
    $appointmentListParams['appointment_day'] = $appointmentDay;
}
if ($appointmentPage > 1) {
    $appointmentListParams['appointment_page'] = (string) $appointmentPage;
}
if ($editAppointmentId > 0) {
    $appointmentListParams['edit_appointment'] = (string) $editAppointmentId;
}
$appointmentReturnQuery = http_build_query($appointmentListParams);
$appointmentActionParams = $appointmentListParams;
unset($appointmentActionParams['edit_appointment']);
$appointmentActionReturnQuery = http_build_query($appointmentActionParams);

$productListParams = [
    'page' => 'products',
];
if ($productsPage > 1) {
    $productListParams['products_page'] = (string) $productsPage;
}
if ($editProductId > 0) {
    $productListParams['edit_product'] = (string) $editProductId;
}
$productReturnQuery = http_build_query($productListParams);
$productActionParams = $productListParams;
unset($productActionParams['edit_product']);
$productActionReturnQuery = http_build_query($productActionParams);

$serviceListParams = [
    'page' => 'services',
];
if ($servicesPage > 1) {
    $serviceListParams['services_page'] = (string) $servicesPage;
}
if ($editServiceId > 0) {
    $serviceListParams['edit_service'] = (string) $editServiceId;
}
$serviceReturnQuery = http_build_query($serviceListParams);
$serviceActionParams = $serviceListParams;
unset($serviceActionParams['edit_service']);
$serviceActionReturnQuery = http_build_query($serviceActionParams);

$financeListParams = [
    'page' => 'finance',
];
if ($financeSearch !== '') {
    $financeListParams['finance_q'] = $financeSearch;
}
if ($financeType !== null) {
    $financeListParams['finance_type'] = $financeType;
}
if ($financePage > 1) {
    $financeListParams['finance_page'] = (string) $financePage;
}
if ($editFinanceId > 0) {
    $financeListParams['edit_finance'] = (string) $editFinanceId;
}
$financeReturnQuery = http_build_query($financeListParams);
$financeActionParams = $financeListParams;
unset($financeActionParams['edit_finance']);
$financeActionReturnQuery = http_build_query($financeActionParams);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $db instanceof PDO) {
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'create_client':
                $nome = trim((string) ($_POST['nome'] ?? ''));
                $telefone = trim((string) ($_POST['telefone'] ?? ''));
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);

                if ($nome === '' || $telefone === '') {
                    throw new RuntimeException('Nome e telefone sao obrigatorios no cadastro de cliente.');
                }

                $categorias = $_POST['categoria'] ?? [];
                if (!is_array($categorias)) {
                    $categorias = [];
                }
                $categorias = array_values(array_filter(array_map(static fn($item) => trim((string) $item), $categorias)));

                $redes = [
                    'instagram' => trim((string) ($_POST['instagram'] ?? '')),
                    'facebook' => trim((string) ($_POST['facebook'] ?? '')),
                    'tiktok' => trim((string) ($_POST['tiktok'] ?? '')),
                    'whatsapp' => trim((string) ($_POST['whatsapp'] ?? '')),
                ];
                $redes = array_filter($redes, static fn($value) => $value !== '');
                $redesJson = $redes === [] ? null : json_encode($redes, JSON_UNESCAPED_UNICODE);
                $photoPath = process_client_photo_upload($_FILES['foto'] ?? null, null);

                $stmt = $db->prepare(
                    'INSERT INTO clientes (nome, endereco, cpf, telefone, data_nascimento, profissao, categoria, descricao, redes_sociais, foto_url)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $nome,
                    nullable_string($_POST['endereco'] ?? null),
                    nullable_string($_POST['cpf'] ?? null),
                    $telefone,
                    nullable_string($_POST['data_nascimento'] ?? null),
                    nullable_string($_POST['profissao'] ?? null),
                    $categorias === [] ? null : implode(', ', $categorias),
                    nullable_string($_POST['descricao'] ?? null),
                    $redesJson,
                    $photoPath,
                ]);

                set_flash('success', 'Cliente cadastrado com sucesso.');
                if (($returnParams['page'] ?? '') !== 'clients') {
                    $returnParams = ['page' => 'clients'];
                }
                unset($returnParams['view']);
                redirect_to($returnParams === [] ? ['page' => 'clients'] : $returnParams);
                break;

            case 'update_client':
                $clientId = as_int($_POST['id'] ?? 0);
                $nome = trim((string) ($_POST['nome'] ?? ''));
                $telefone = trim((string) ($_POST['telefone'] ?? ''));
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);

                if ($clientId <= 0 || $nome === '' || $telefone === '') {
                    throw new RuntimeException('Dados invalidos para atualizar cliente.');
                }

                $categorias = $_POST['categoria'] ?? [];
                if (!is_array($categorias)) {
                    $categorias = [];
                }
                $categorias = array_values(array_filter(array_map(static fn($item) => trim((string) $item), $categorias)));

                $redes = [
                    'instagram' => trim((string) ($_POST['instagram'] ?? '')),
                    'facebook' => trim((string) ($_POST['facebook'] ?? '')),
                    'tiktok' => trim((string) ($_POST['tiktok'] ?? '')),
                    'whatsapp' => trim((string) ($_POST['whatsapp'] ?? '')),
                ];
                $redes = array_filter($redes, static fn($value) => $value !== '');
                $redesJson = $redes === [] ? null : json_encode($redes, JSON_UNESCAPED_UNICODE);
                $currentPhoto = nullable_string($_POST['current_foto_url'] ?? null);
                if (isset($_POST['remove_foto']) && $_POST['remove_foto'] === '1') {
                    delete_client_photo($currentPhoto);
                    $currentPhoto = null;
                }

                $photoPath = process_client_photo_upload($_FILES['foto'] ?? null, $currentPhoto);

                $stmt = $db->prepare(
                    'UPDATE clientes
                     SET nome = ?, endereco = ?, cpf = ?, telefone = ?, data_nascimento = ?, profissao = ?, categoria = ?, descricao = ?, redes_sociais = ?, foto_url = ?
                     WHERE id = ?'
                );
                $stmt->execute([
                    $nome,
                    nullable_string($_POST['endereco'] ?? null),
                    nullable_string($_POST['cpf'] ?? null),
                    $telefone,
                    nullable_string($_POST['data_nascimento'] ?? null),
                    nullable_string($_POST['profissao'] ?? null),
                    $categorias === [] ? null : implode(', ', $categorias),
                    nullable_string($_POST['descricao'] ?? null),
                    $redesJson,
                    $photoPath,
                    $clientId,
                ]);

                set_flash('success', 'Ficha de cliente atualizada.');
                if (($returnParams['page'] ?? '') !== 'clients') {
                    $returnParams = ['page' => 'clients'];
                }
                $returnParams['view'] = (string) $clientId;
                redirect_to($returnParams);
                break;

            case 'delete_client':
                $clientId = as_int($_POST['id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);
                if ($clientId <= 0) {
                    throw new RuntimeException('Cliente invalido para exclusao.');
                }

                $currentClient = fetch_one($db, 'SELECT foto_url FROM clientes WHERE id = ?', [$clientId]);
                if ($currentClient !== null) {
                    delete_client_photo(nullable_string($currentClient['foto_url'] ?? null));
                }

                $stmt = $db->prepare('DELETE FROM clientes WHERE id = ?');
                $stmt->execute([$clientId]);

                set_flash('success', 'Cliente removido.');
                if (($returnParams['page'] ?? '') !== 'clients') {
                    $returnParams = ['page' => 'clients'];
                }
                unset($returnParams['view']);
                redirect_to($returnParams === [] ? ['page' => 'clients'] : $returnParams);
                break;

            case 'add_treatment_note':
                $clientId = as_int($_POST['client_id'] ?? 0);
                $note = trim((string) ($_POST['anotacao'] ?? ''));
                $registerDate = trim((string) ($_POST['data_registro'] ?? date('Y-m-d')));
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);

                if ($clientId <= 0 || $note === '') {
                    throw new RuntimeException('Anotacao invalida para historico de tratamento.');
                }

                $photoPath = $treatmentNoteSupportsPhotos ? process_treatment_photo_upload($_FILES['foto_tratamento'] ?? null) : null;

                try {
                    if ($treatmentNoteSupportsPhotos) {
                        $photosJson = $photoPath !== null ? json_encode([$photoPath], JSON_UNESCAPED_SLASHES) : null;
                        $stmt = $db->prepare('INSERT INTO historico_tratamentos (cliente_id, data_registro, anotacao, fotos) VALUES (?, ?, ?, ?)');
                        $stmt->execute([$clientId, $registerDate, $note, $photosJson]);
                    } else {
                        $stmt = $db->prepare('INSERT INTO historico_tratamentos (cliente_id, data_registro, anotacao) VALUES (?, ?, ?)');
                        $stmt->execute([$clientId, $registerDate, $note]);
                    }
                } catch (Throwable $exception) {
                    delete_treatment_photo($photoPath);
                    throw $exception;
                }

                set_flash('success', 'Anotacao adicionada ao historico.');
                if (($returnParams['page'] ?? '') !== 'clients') {
                    $returnParams = ['page' => 'clients'];
                }
                $returnParams['view'] = (string) $clientId;
                redirect_to($returnParams);
                break;

            case 'delete_treatment_note':
                $noteId = as_int($_POST['note_id'] ?? 0);
                $clientId = as_int($_POST['client_id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);

                if ($noteId <= 0 || $clientId <= 0) {
                    throw new RuntimeException('Registro invalido para exclusao.');
                }

                if ($treatmentNoteSupportsPhotos) {
                    $noteRow = fetch_one($db, 'SELECT fotos FROM historico_tratamentos WHERE id = ? AND cliente_id = ?', [$noteId, $clientId]);
                    if ($noteRow !== null) {
                        $photos = parse_treatment_note_photos(nullable_string($noteRow['fotos'] ?? null));
                        foreach ($photos as $photo) {
                            delete_treatment_photo($photo);
                        }
                    }
                }

                $stmt = $db->prepare('DELETE FROM historico_tratamentos WHERE id = ? AND cliente_id = ?');
                $stmt->execute([$noteId, $clientId]);

                set_flash('success', 'Anotacao removida.');
                if (($returnParams['page'] ?? '') !== 'clients') {
                    $returnParams = ['page' => 'clients'];
                }
                $returnParams['view'] = (string) $clientId;
                redirect_to($returnParams);
                break;

            case 'create_product':
            case 'update_product':
                $productId = as_int($_POST['id'] ?? 0);
                $nome = trim((string) ($_POST['nome'] ?? ''));
                $marca = nullable_string($_POST['marca'] ?? null);
                $preco = (float) ($_POST['preco'] ?? 0);
                $estoque = as_int($_POST['estoque'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $productReturnAllowed);

                if ($nome === '' || $preco <= 0) {
                    throw new RuntimeException('Produto precisa de nome e preco maior que zero.');
                }

                if ($action === 'create_product') {
                    $stmt = $db->prepare('INSERT INTO produtos (nome, marca, descricao, preco, estoque) VALUES (?, ?, ?, ?, ?)');
                    $stmt->execute([
                        $nome,
                        $productSupportsBrand ? $marca : null,
                        nullable_string($_POST['descricao'] ?? null),
                        $preco,
                        $estoque,
                    ]);
                    set_flash('success', 'Produto cadastrado.');
                    if (($returnParams['page'] ?? '') !== 'products') {
                        $returnParams = ['page' => 'products'];
                    }
                    unset($returnParams['edit_product']);
                    redirect_to($returnParams === [] ? ['page' => 'products'] : $returnParams);
                }

                if ($productId <= 0) {
                    throw new RuntimeException('Produto invalido para atualizacao.');
                }

                $stmt = $db->prepare('UPDATE produtos SET nome = ?, marca = ?, descricao = ?, preco = ?, estoque = ? WHERE id = ?');
                $stmt->execute([
                    $nome,
                    $productSupportsBrand ? $marca : null,
                    nullable_string($_POST['descricao'] ?? null),
                    $preco,
                    $estoque,
                    $productId,
                ]);

                set_flash('success', 'Produto atualizado.');
                if (($returnParams['page'] ?? '') !== 'products') {
                    $returnParams = ['page' => 'products'];
                }
                unset($returnParams['edit_product']);
                redirect_to($returnParams === [] ? ['page' => 'products'] : $returnParams);
                break;

            case 'delete_product':
                $productId = as_int($_POST['id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $productReturnAllowed);
                if ($productId <= 0) {
                    throw new RuntimeException('Produto invalido para exclusao.');
                }

                $stmt = $db->prepare('DELETE FROM produtos WHERE id = ?');
                $stmt->execute([$productId]);

                set_flash('success', 'Produto removido.');
                if (($returnParams['page'] ?? '') !== 'products') {
                    $returnParams = ['page' => 'products'];
                }
                if (($returnParams['edit_product'] ?? '') === (string) $productId) {
                    unset($returnParams['edit_product']);
                }
                redirect_to($returnParams === [] ? ['page' => 'products'] : $returnParams);
                break;

            case 'create_service':
            case 'update_service':
                $serviceId = as_int($_POST['id'] ?? 0);
                $nome = trim((string) ($_POST['nome'] ?? ''));
                $preco = (float) ($_POST['preco'] ?? 0);
                $duracao = as_int($_POST['duracao_minutos'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $serviceReturnAllowed);

                if ($nome === '' || $preco <= 0 || $duracao <= 0) {
                    throw new RuntimeException('Servico precisa de nome, preco e duracao validos.');
                }

                if ($action === 'create_service') {
                    $stmt = $db->prepare('INSERT INTO servicos (nome, descricao, preco, duracao_minutos) VALUES (?, ?, ?, ?)');
                    $stmt->execute([
                        $nome,
                        nullable_string($_POST['descricao'] ?? null),
                        $preco,
                        $duracao,
                    ]);

                    set_flash('success', 'Servico cadastrado.');
                    if (($returnParams['page'] ?? '') !== 'services') {
                        $returnParams = ['page' => 'services'];
                    }
                    unset($returnParams['edit_service']);
                    redirect_to($returnParams === [] ? ['page' => 'services'] : $returnParams);
                }

                if ($serviceId <= 0) {
                    throw new RuntimeException('Servico invalido para atualizacao.');
                }

                $stmt = $db->prepare('UPDATE servicos SET nome = ?, descricao = ?, preco = ?, duracao_minutos = ? WHERE id = ?');
                $stmt->execute([
                    $nome,
                    nullable_string($_POST['descricao'] ?? null),
                    $preco,
                    $duracao,
                    $serviceId,
                ]);

                set_flash('success', 'Servico atualizado.');
                if (($returnParams['page'] ?? '') !== 'services') {
                    $returnParams = ['page' => 'services'];
                }
                unset($returnParams['edit_service']);
                redirect_to($returnParams === [] ? ['page' => 'services'] : $returnParams);
                break;

            case 'delete_service':
                $serviceId = as_int($_POST['id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $serviceReturnAllowed);
                if ($serviceId <= 0) {
                    throw new RuntimeException('Servico invalido para exclusao.');
                }

                $stmt = $db->prepare('DELETE FROM servicos WHERE id = ?');
                $stmt->execute([$serviceId]);

                set_flash('success', 'Servico removido.');
                if (($returnParams['page'] ?? '') !== 'services') {
                    $returnParams = ['page' => 'services'];
                }
                if (($returnParams['edit_service'] ?? '') === (string) $serviceId) {
                    unset($returnParams['edit_service']);
                }
                redirect_to($returnParams === [] ? ['page' => 'services'] : $returnParams);
                break;

            case 'create_appointment':
                $clientId = as_int($_POST['cliente_id'] ?? 0);
                $serviceIds = normalize_int_list($_POST['servico_ids'] ?? [], as_int($_POST['servico_id'] ?? 0));
                $serviceId = $serviceIds[0] ?? 0;
                $dateTime = trim((string) ($_POST['data_hora'] ?? ''));
                $status = trim((string) ($_POST['status'] ?? 'Agendado'));
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $appointmentReturnAllowed);
                $repeatInterval = as_int($_POST['repeat_interval_days'] ?? 0);
                $repeatMode = trim((string) ($_POST['repeat_mode'] ?? 'count'));
                $repeatCount = as_int($_POST['repeat_count'] ?? 1);

                if (!in_array($status, APPOINTMENT_STATUSES, true)) {
                    $status = 'Agendado';
                }

                $repeatInterval = min(3650, max(0, $repeatInterval));

                if (!in_array($repeatMode, ['count', 'permanent'], true)) {
                    $repeatMode = 'count';
                }

                $repeatCount = min(APPOINTMENT_PERMANENT_LIMIT, max(1, $repeatCount));

                if ($clientId <= 0 || $serviceId <= 0 || $dateTime === '') {
                    throw new RuntimeException('Dados invalidos para novo agendamento.');
                }

                $serviceExistsSql = 'SELECT COUNT(*) FROM servicos WHERE id IN (' . implode(', ', array_fill(0, count($serviceIds), '?')) . ')';
                $serviceExistsCount = (int) (fetch_scalar($db, $serviceExistsSql, $serviceIds) ?: 0);
                if ($serviceExistsCount !== count($serviceIds)) {
                    throw new RuntimeException('Um ou mais servicos selecionados nao existem.');
                }

                $baseDateTime = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $dateTime);
                if (!$baseDateTime instanceof DateTimeImmutable) {
                    throw new RuntimeException('Data e hora invalidas para agendamento.');
                }

                $occurrences = 1;
                if ($repeatInterval > 0) {
                    $occurrences = $repeatMode === 'permanent' ? APPOINTMENT_PERMANENT_LIMIT : $repeatCount;
                }

                $insertAppointmentStmt = $db->prepare(
                    'INSERT INTO agendamentos (cliente_id, servico_id, data_hora, status, observacoes)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $insertAppointmentServiceStmt = null;
                if ($appointmentSupportsMultipleServices) {
                    $insertAppointmentServiceStmt = $db->prepare(
                        'INSERT INTO agendamento_servicos (agendamento_id, servico_id, ordem) VALUES (?, ?, ?)'
                    );
                }

                $notesValue = nullable_string($_POST['observacoes'] ?? null);
                $db->beginTransaction();
                try {
                    for ($index = 0; $index < $occurrences; $index++) {
                        $eventDate = $repeatInterval > 0
                            ? $baseDateTime->modify('+' . ($repeatInterval * $index) . ' days')
                            : $baseDateTime;

                        $insertAppointmentStmt->execute([
                            $clientId,
                            $serviceId,
                            $eventDate->format('Y-m-d H:i:s'),
                            $status,
                            $notesValue,
                        ]);

                        if ($insertAppointmentServiceStmt !== null) {
                            $createdAppointmentId = (int) $db->lastInsertId();
                            foreach ($serviceIds as $order => $serviceRefId) {
                                $insertAppointmentServiceStmt->execute([$createdAppointmentId, $serviceRefId, $order]);
                            }
                        }
                    }

                    $db->commit();
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }

                if ($repeatInterval > 0) {
                    if ($repeatMode === 'permanent') {
                        set_flash('success', 'Agendamento recorrente criado em modo sempre (' . (string) APPOINTMENT_PERMANENT_LIMIT . ' sessoes geradas automaticamente).');
                    } else {
                        set_flash('success', 'Agendamento recorrente criado com ' . (string) $occurrences . ' sessoes.');
                    }
                } else {
                    set_flash('success', 'Agendamento criado.');
                }
                if (($returnParams['page'] ?? '') !== 'appointments') {
                    $returnParams = ['page' => 'appointments'];
                }
                unset($returnParams['edit_appointment']);
                redirect_to($returnParams);
                break;

            case 'update_appointment':
                $appointmentId = as_int($_POST['id'] ?? 0);
                $clientId = as_int($_POST['cliente_id'] ?? 0);
                $serviceIds = normalize_int_list($_POST['servico_ids'] ?? [], as_int($_POST['servico_id'] ?? 0));
                $serviceId = $serviceIds[0] ?? 0;
                $dateTime = trim((string) ($_POST['data_hora'] ?? ''));
                $status = trim((string) ($_POST['status'] ?? 'Agendado'));
                $notesValue = nullable_string($_POST['observacoes'] ?? null);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $appointmentReturnAllowed);

                if ($appointmentId <= 0 || $clientId <= 0 || $serviceId <= 0 || $dateTime === '') {
                    throw new RuntimeException('Dados invalidos para atualizar agendamento.');
                }

                if (!in_array($status, APPOINTMENT_STATUSES, true)) {
                    throw new RuntimeException('Status de agendamento invalido.');
                }

                $appointmentDate = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $dateTime);
                if (!$appointmentDate instanceof DateTimeImmutable) {
                    throw new RuntimeException('Data e hora invalidas para agendamento.');
                }

                $serviceExistsSql = 'SELECT COUNT(*) FROM servicos WHERE id IN (' . implode(', ', array_fill(0, count($serviceIds), '?')) . ')';
                $serviceExistsCount = (int) (fetch_scalar($db, $serviceExistsSql, $serviceIds) ?: 0);
                if ($serviceExistsCount !== count($serviceIds)) {
                    throw new RuntimeException('Um ou mais servicos selecionados nao existem.');
                }

                $db->beginTransaction();
                try {
                    $stmt = $db->prepare(
                        'UPDATE agendamentos
                         SET cliente_id = ?, servico_id = ?, data_hora = ?, status = ?, observacoes = ?
                         WHERE id = ?'
                    );
                    $stmt->execute([
                        $clientId,
                        $serviceId,
                        $appointmentDate->format('Y-m-d H:i:s'),
                        $status,
                        $notesValue,
                        $appointmentId,
                    ]);

                    if ($appointmentSupportsMultipleServices) {
                        $db->prepare('DELETE FROM agendamento_servicos WHERE agendamento_id = ?')->execute([$appointmentId]);
                        $insertAppointmentServiceStmt = $db->prepare(
                            'INSERT INTO agendamento_servicos (agendamento_id, servico_id, ordem) VALUES (?, ?, ?)'
                        );
                        foreach ($serviceIds as $order => $serviceRefId) {
                            $insertAppointmentServiceStmt->execute([$appointmentId, $serviceRefId, $order]);
                        }
                    }

                    $db->commit();
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }

                set_flash('success', 'Agendamento atualizado.');
                if (($returnParams['page'] ?? '') !== 'appointments') {
                    $returnParams = ['page' => 'appointments'];
                }
                unset($returnParams['edit_appointment']);
                redirect_to($returnParams);
                break;

            case 'update_appointment_status':
                $appointmentId = as_int($_POST['id'] ?? 0);
                $status = trim((string) ($_POST['status'] ?? ''));
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $appointmentReturnAllowed);

                if ($appointmentId <= 0 || !in_array($status, APPOINTMENT_STATUSES, true)) {
                    throw new RuntimeException('Status de agendamento invalido.');
                }

                $stmt = $db->prepare('UPDATE agendamentos SET status = ? WHERE id = ?');
                $stmt->execute([$status, $appointmentId]);

                set_flash('success', 'Status do agendamento atualizado.');
                if (($returnParams['page'] ?? '') !== 'appointments') {
                    $returnParams = ['page' => 'appointments'];
                }
                redirect_to($returnParams);
                break;

            case 'delete_appointment':
                $appointmentId = as_int($_POST['id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $appointmentReturnAllowed);
                if ($appointmentId <= 0) {
                    throw new RuntimeException('Agendamento invalido para exclusao.');
                }

                $stmt = $db->prepare('DELETE FROM agendamentos WHERE id = ?');
                $stmt->execute([$appointmentId]);

                set_flash('success', 'Agendamento removido.');
                if (($returnParams['page'] ?? '') !== 'appointments') {
                    $returnParams = ['page' => 'appointments'];
                }
                redirect_to($returnParams);
                break;

            case 'create_finance':
            case 'update_finance':
                $financeId = as_int($_POST['id'] ?? 0);
                $tipo = trim((string) ($_POST['tipo'] ?? ''));
                $categoria = trim((string) ($_POST['categoria'] ?? ''));
                $despesaTipo = nullable_string($_POST['despesa_tipo'] ?? null);
                $descricao = trim((string) ($_POST['descricao'] ?? ''));
                $valor = (float) ($_POST['valor'] ?? 0);
                $paymentMethod = nullable_string($_POST['metodo_pagamento'] ?? null);
                $dataMovimentacao = trim((string) ($_POST['data_movimentacao'] ?? ''));
                $appointmentId = as_int($_POST['agendamento_id'] ?? 0);
                $productId = as_int($_POST['produto_id'] ?? 0);
                $productQuantity = as_int($_POST['quantidade_produto'] ?? 0);
                $linkedClientId = as_int($_POST['client_id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $financeReturnAllowed);

                if (!in_array($tipo, ['Receita', 'Despesa'], true) || !in_array($categoria, FINANCE_CATEGORIES, true)) {
                    throw new RuntimeException('Tipo ou categoria financeira invalida.');
                }

                if ($action === 'update_finance' && $financeId <= 0) {
                    throw new RuntimeException('Lancamento invalido para atualizacao.');
                }

                if ($financeSupportsExpenseType) {
                    if ($tipo === 'Despesa') {
                        if ($despesaTipo === null || !in_array($despesaTipo, FINANCE_EXPENSE_TYPES, true)) {
                            throw new RuntimeException('Tipo da despesa invalido.');
                        }
                    } else {
                        $despesaTipo = null;
                    }
                } else {
                    $despesaTipo = null;
                }

                if ($descricao === '' || $valor <= 0 || $dataMovimentacao === '') {
                    throw new RuntimeException('Descricao, valor e data sao obrigatorios no financeiro.');
                }

                if ($financeSupportsPaymentMethod) {
                    if ($paymentMethod !== null && !in_array($paymentMethod, FINANCE_PAYMENT_METHODS, true)) {
                        throw new RuntimeException('Metodo de pagamento invalido.');
                    }
                } else {
                    $paymentMethod = null;
                }

                if ($productId <= 0) {
                    $productQuantity = 0;
                } elseif ($financeSupportsProductQuantity && $productQuantity <= 0) {
                    throw new RuntimeException('Informe uma quantidade valida para movimentacao de produto.');
                } else {
                    $productQuantity = $financeSupportsProductQuantity ? $productQuantity : 0;
                }

                if ($linkedClientId > 0) {
                    $existsClient = (int) (fetch_scalar($db, 'SELECT COUNT(*) FROM clientes WHERE id = ?', [$linkedClientId]) ?: 0);
                    if ($existsClient === 0) {
                        throw new RuntimeException('Cliente informado no vinculo financeiro nao existe.');
                    }
                }

                if (!$financeSupportsClientLink) {
                    $linkedClientId = 0;
                }

                $newDelta = $financeSupportsProductQuantity ? finance_stock_delta($tipo, $productId, $productQuantity) : 0;

                $db->beginTransaction();
                try {
                    if ($action === 'update_finance') {
                        $currentFinance = fetch_one(
                            $db,
                            'SELECT id, tipo, produto_id' . ($financeSupportsProductQuantity ? ', quantidade_produto' : ', NULL AS quantidade_produto') . ' FROM financeiro WHERE id = ?',
                            [$financeId]
                        );

                        if ($currentFinance === null) {
                            throw new RuntimeException('Lancamento financeiro nao encontrado para atualizacao.');
                        }

                        $oldDelta = $financeSupportsProductQuantity
                            ? finance_stock_delta(
                                (string) $currentFinance['tipo'],
                                as_int($currentFinance['produto_id'] ?? 0),
                                as_int($currentFinance['quantidade_produto'] ?? 0)
                            )
                            : 0;

                        apply_product_stock_delta($db, as_int($currentFinance['produto_id'] ?? 0), -$oldDelta);
                        apply_product_stock_delta($db, $productId, $newDelta);

                        $updateColumns = [
                            'tipo = ?',
                            'categoria = ?',
                            'descricao = ?',
                            'valor = ?',
                            'data_movimentacao = ?',
                            'agendamento_id = ?',
                            'produto_id = ?',
                        ];
                        $updateValues = [
                            $tipo,
                            $categoria,
                            $descricao,
                            $valor,
                            $dataMovimentacao,
                            $appointmentId > 0 ? $appointmentId : null,
                            $productId > 0 ? $productId : null,
                        ];

                        if ($financeSupportsExpenseType) {
                            $updateColumns[] = 'despesa_tipo = ?';
                            $updateValues[] = $despesaTipo;
                        }
                        if ($financeSupportsPaymentMethod) {
                            $updateColumns[] = 'metodo_pagamento = ?';
                            $updateValues[] = $paymentMethod;
                        }
                        if ($financeSupportsProductQuantity) {
                            $updateColumns[] = 'quantidade_produto = ?';
                            $updateValues[] = $productQuantity > 0 ? $productQuantity : null;
                        }
                        if ($financeSupportsClientLink) {
                            $updateColumns[] = 'client_id = ?';
                            $updateValues[] = $linkedClientId > 0 ? $linkedClientId : null;
                        }

                        $updateValues[] = $financeId;
                        $stmt = $db->prepare(
                            'UPDATE financeiro SET ' . implode(', ', $updateColumns) . ' WHERE id = ?'
                        );
                        $stmt->execute($updateValues);

                        $db->commit();
                        set_flash('success', 'Lancamento financeiro atualizado.');
                    } else {
                        apply_product_stock_delta($db, $productId, $newDelta);

                        $insertColumns = ['tipo', 'categoria', 'descricao', 'valor', 'data_movimentacao', 'agendamento_id', 'produto_id'];
                        $insertValues = [
                            $tipo,
                            $categoria,
                            $descricao,
                            $valor,
                            $dataMovimentacao,
                            $appointmentId > 0 ? $appointmentId : null,
                            $productId > 0 ? $productId : null,
                        ];

                        if ($financeSupportsExpenseType) {
                            $insertColumns[] = 'despesa_tipo';
                            $insertValues[] = $despesaTipo;
                        }
                        if ($financeSupportsPaymentMethod) {
                            $insertColumns[] = 'metodo_pagamento';
                            $insertValues[] = $paymentMethod;
                        }
                        if ($financeSupportsProductQuantity) {
                            $insertColumns[] = 'quantidade_produto';
                            $insertValues[] = $productQuantity > 0 ? $productQuantity : null;
                        }
                        if ($financeSupportsClientLink) {
                            $insertColumns[] = 'client_id';
                            $insertValues[] = $linkedClientId > 0 ? $linkedClientId : null;
                        }

                        $insertPlaceholders = implode(', ', array_fill(0, count($insertColumns), '?'));
                        $stmt = $db->prepare(
                            'INSERT INTO financeiro (' . implode(', ', $insertColumns) . ') VALUES (' . $insertPlaceholders . ')'
                        );
                        $stmt->execute($insertValues);

                        $db->commit();
                        set_flash('success', 'Lancamento financeiro registrado.');
                    }
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }

                if (($returnParams['page'] ?? '') !== 'finance') {
                    $returnParams = ['page' => 'finance'];
                }
                unset($returnParams['edit_finance']);
                redirect_to($returnParams);
                break;

            case 'delete_finance':
                $financeId = as_int($_POST['id'] ?? 0);
                $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $financeReturnAllowed);
                if ($financeId <= 0) {
                    throw new RuntimeException('Lancamento invalido para exclusao.');
                }

                $db->beginTransaction();
                try {
                    $financeRow = fetch_one(
                        $db,
                        'SELECT id, tipo, produto_id' . ($financeSupportsProductQuantity ? ', quantidade_produto' : ', NULL AS quantidade_produto') . ' FROM financeiro WHERE id = ?',
                        [$financeId]
                    );

                    if ($financeRow === null) {
                        throw new RuntimeException('Lancamento financeiro nao encontrado para exclusao.');
                    }

                    if ($financeSupportsProductQuantity) {
                        $delta = finance_stock_delta(
                            (string) $financeRow['tipo'],
                            as_int($financeRow['produto_id'] ?? 0),
                            as_int($financeRow['quantidade_produto'] ?? 0)
                        );
                        apply_product_stock_delta($db, as_int($financeRow['produto_id'] ?? 0), -$delta);
                    }

                    $stmt = $db->prepare('DELETE FROM financeiro WHERE id = ?');
                    $stmt->execute([$financeId]);
                    $db->commit();
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }

                set_flash('success', 'Lancamento removido.');
                if (($returnParams['page'] ?? '') !== 'finance') {
                    $returnParams = ['page' => 'finance'];
                }
                if (($returnParams['edit_finance'] ?? '') === (string) $financeId) {
                    unset($returnParams['edit_finance']);
                }
                redirect_to($returnParams);
                break;
        }
    } catch (Throwable $exception) {
        set_flash('danger', 'Erro: ' . $exception->getMessage());

        $fallbackPage = $page;
        if ($action === 'update_client' || $action === 'add_treatment_note' || $action === 'delete_treatment_note') {
            $clientId = as_int($_POST['id'] ?? ($_POST['client_id'] ?? 0));
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'clients') {
                $returnParams = ['page' => 'clients'];
            }
            if ($clientId > 0) {
                $returnParams['view'] = (string) $clientId;
                redirect_to($returnParams);
            }
            redirect_to($returnParams === [] ? ['page' => 'clients'] : $returnParams);
        }

        if ($action === 'create_client' || $action === 'delete_client') {
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $clientReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'clients') {
                $returnParams = ['page' => 'clients'];
            }
            unset($returnParams['view']);
            redirect_to($returnParams === [] ? ['page' => 'clients'] : $returnParams);
        }

        if ($action === 'create_appointment' || $action === 'update_appointment' || $action === 'update_appointment_status' || $action === 'delete_appointment') {
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $appointmentReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'appointments') {
                $returnParams = ['page' => 'appointments'];
            }
            if ($action === 'update_appointment') {
                $appointmentId = as_int($_POST['id'] ?? 0);
                if ($appointmentId > 0) {
                    $returnParams['edit_appointment'] = (string) $appointmentId;
                }
            }
            redirect_to($returnParams);
        }

        if ($action === 'create_finance' || $action === 'update_finance' || $action === 'delete_finance') {
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $financeReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'finance') {
                $returnParams = ['page' => 'finance'];
            }
            if ($action === 'update_finance') {
                $financeId = as_int($_POST['id'] ?? 0);
                if ($financeId > 0) {
                    $returnParams['edit_finance'] = (string) $financeId;
                }
            }
            redirect_to($returnParams);
        }

        if ($action === 'create_product' || $action === 'update_product' || $action === 'delete_product') {
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $productReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'products') {
                $returnParams = ['page' => 'products'];
            }
            if ($action === 'update_product') {
                $productId = as_int($_POST['id'] ?? 0);
                if ($productId > 0) {
                    $returnParams['edit_product'] = (string) $productId;
                }
            }
            redirect_to($returnParams);
        }

        if ($action === 'create_service' || $action === 'update_service' || $action === 'delete_service') {
            $returnParams = parse_return_query(nullable_string($_POST['return_query'] ?? null), $serviceReturnAllowed);
            if (($returnParams['page'] ?? '') !== 'services') {
                $returnParams = ['page' => 'services'];
            }
            if ($action === 'update_service') {
                $serviceId = as_int($_POST['id'] ?? 0);
                if ($serviceId > 0) {
                    $returnParams['edit_service'] = (string) $serviceId;
                }
            }
            redirect_to($returnParams);
        }

        redirect_to(['page' => $fallbackPage]);
    }
}

$flash = get_flash();

$stats = [
    'appointments_today' => 0,
    'revenue_month' => 0.0,
    'expense_month' => 0.0,
    'clients_total' => 0,
    'balance_month' => 0.0,
];
$upcomingAppointments = [];

$clients = [];
$clientsTotal = 0;
$clientsTotalPages = 1;
$selectedClient = null;
$selectedClientCategories = [];
$selectedClientSocial = [];
$treatmentNotes = [];
$clientViewNotFound = false;

$products = [];
$productOptions = [];
$productsTotal = 0;
$productsTotalPages = 1;
$editingProduct = null;

$services = [];
$servicesTotal = 0;
$servicesTotalPages = 1;
$editingService = null;

$appointments = [];
$appointmentsForFinance = [];
$appointmentsTotal = 0;
$appointmentsTotalPages = 1;
$editingAppointment = null;
$editingAppointmentServiceIds = [];
$clientOptions = [];
$serviceOptions = [];

$financeEntries = [];
$editingFinance = null;
$financeTotal = 0;
$financeTotalPages = 1;
$financeSummary = [
    'Receita' => 0.0,
    'Despesa' => 0.0,
    'Saldo' => 0.0,
];

$reportRows = [];
$reportRowsExport = [];
$reportTotalPages = 1;
$reportSummary = [
    'Receita' => 0.0,
    'Despesa' => 0.0,
    'Saldo' => 0.0,
    'Total' => 0,
];

$clientsPageWindow = [1];
$productsPageWindow = [1];
$servicesPageWindow = [1];
$appointmentsPageWindow = [1];
$financePageWindow = [1];
$reportPageWindow = [1];

$appointmentCalendarCounts = [];
$appointmentCalendarStatusCounts = [];
$appointmentCalendarCells = [];
$appointmentWeekCells = [];
$appointmentDailyMap = [];
$appointmentStatusTotals = array_fill_keys(APPOINTMENT_STATUSES, 0);
$appointmentDayPanelInitial = $appointmentDay;
$appointmentDailyMapJson = '{}';
$appointmentMonthLabel = '';
$appointmentMonthPrev = $appointmentMonth;
$appointmentMonthNext = $appointmentMonth;
$appointmentWeekLabel = '';
$appointmentWeekStart = $appointmentWeek;
$appointmentWeekEnd = $appointmentWeek;
$appointmentWeekPrev = $appointmentWeek;
$appointmentWeekNext = $appointmentWeek;

if ($db instanceof PDO) {
    $financeClientJoin = $financeSupportsClientLink ? 'LEFT JOIN clientes fc ON fc.id = f.client_id' : '';
    $financeClientNameExpr = $financeSupportsClientLink ? 'COALESCE(fc.nome, c.nome)' : 'c.nome';
    $appointmentServiceJoin = '';
    $appointmentServiceNameExpr = 's.nome';
    if ($appointmentSupportsMultipleServices) {
        $appointmentServiceJoin = "
         LEFT JOIN (
             SELECT aps.agendamento_id,
                    GROUP_CONCAT(sv.nome ORDER BY aps.ordem ASC, sv.nome ASC SEPARATOR ', ') AS servicos_nomes
             FROM agendamento_servicos aps
             INNER JOIN servicos sv ON sv.id = aps.servico_id
             GROUP BY aps.agendamento_id
         ) apm ON apm.agendamento_id = a.id";
        $appointmentServiceNameExpr = 'COALESCE(apm.servicos_nomes, s.nome)';
    }

    $appointmentMonthDate = DateTimeImmutable::createFromFormat('Y-m-d', $appointmentMonth . '-01');
    if (!$appointmentMonthDate instanceof DateTimeImmutable) {
        $appointmentMonthDate = new DateTimeImmutable('first day of this month');
        $appointmentMonth = $appointmentMonthDate->format('Y-m');
    }

    $monthStart = $appointmentMonthDate->format('Y-m-01 00:00:00');
    $monthEnd = $appointmentMonthDate->modify('last day of this month')->format('Y-m-d 23:59:59');
    $monthNames = [
        'January' => 'Janeiro',
        'February' => 'Fevereiro',
        'March' => 'Marco',
        'April' => 'Abril',
        'May' => 'Maio',
        'June' => 'Junho',
        'July' => 'Julho',
        'August' => 'Agosto',
        'September' => 'Setembro',
        'October' => 'Outubro',
        'November' => 'Novembro',
        'December' => 'Dezembro',
    ];
    $monthText = $monthNames[$appointmentMonthDate->format('F')] ?? $appointmentMonthDate->format('F');
    $appointmentMonthLabel = $monthText . ' ' . $appointmentMonthDate->format('Y');
    $appointmentMonthPrev = $appointmentMonthDate->modify('-1 month')->format('Y-m');
    $appointmentMonthNext = $appointmentMonthDate->modify('+1 month')->format('Y-m');

    $weekAnchorDate = DateTimeImmutable::createFromFormat('Y-m-d', $appointmentWeek);
    if (!$weekAnchorDate instanceof DateTimeImmutable) {
        $weekAnchorDate = $appointmentMonthDate;
    }
    $weekStartDate = $weekAnchorDate->modify('monday this week');
    $weekEndDate = $weekStartDate->modify('+6 days');
    $appointmentWeekStart = $weekStartDate->format('Y-m-d');
    $appointmentWeekEnd = $weekEndDate->format('Y-m-d');
    $appointmentWeekPrev = $weekStartDate->modify('-7 days')->format('Y-m-d');
    $appointmentWeekNext = $weekStartDate->modify('+7 days')->format('Y-m-d');
    $appointmentWeekLabel = $weekStartDate->format('d/m') . ' a ' . $weekEndDate->format('d/m');

    $stats['appointments_today'] = (int) ($db->query("SELECT COUNT(*) FROM agendamentos WHERE DATE(data_hora) = CURDATE()")->fetchColumn() ?: 0);
    $stats['revenue_month'] = (float) ($db->query("SELECT COALESCE(SUM(valor), 0) FROM financeiro WHERE tipo = 'Receita' AND YEAR(data_movimentacao) = YEAR(CURDATE()) AND MONTH(data_movimentacao) = MONTH(CURDATE())")->fetchColumn() ?: 0);
    $stats['expense_month'] = (float) ($db->query("SELECT COALESCE(SUM(valor), 0) FROM financeiro WHERE tipo = 'Despesa' AND YEAR(data_movimentacao) = YEAR(CURDATE()) AND MONTH(data_movimentacao) = MONTH(CURDATE())")->fetchColumn() ?: 0);
    $stats['clients_total'] = (int) ($db->query('SELECT COUNT(*) FROM clientes')->fetchColumn() ?: 0);
    $stats['balance_month'] = $stats['revenue_month'] - $stats['expense_month'];

    $upcomingAppointments = fetch_all(
        $db,
        'SELECT a.id, a.data_hora, a.status, c.nome AS cliente_nome, ' . $appointmentServiceNameExpr . ' AS servico_nome
         FROM agendamentos a
         INNER JOIN clientes c ON c.id = a.cliente_id
            LEFT JOIN servicos s ON s.id = a.servico_id' . $appointmentServiceJoin . '
         WHERE a.data_hora >= NOW()
         ORDER BY a.data_hora ASC
         LIMIT 5'
    );

    $clientWhere = [];
    $clientParams = [];
    if ($clientSearch !== '') {
        $clientWhere[] = '(nome LIKE :client_q OR telefone LIKE :client_q OR cpf LIKE :client_q)';
        $clientParams[':client_q'] = '%' . $clientSearch . '%';
    }

    $clientWhereSql = $clientWhere === [] ? '' : ' WHERE ' . implode(' AND ', $clientWhere);
    $clientsTotal = (int) (fetch_scalar($db, 'SELECT COUNT(*) FROM clientes' . $clientWhereSql, $clientParams) ?: 0);
    $clientsTotalPages = max(1, (int) ceil($clientsTotal / $clientsPerPage));
    $clientPage = min($clientPage, $clientsTotalPages);
    $clientOffset = ($clientPage - 1) * $clientsPerPage;

    $clients = fetch_all(
        $db,
        'SELECT * FROM clientes' . $clientWhereSql . ' ORDER BY nome ASC LIMIT ' . $clientsPerPage . ' OFFSET ' . $clientOffset,
        $clientParams
    );

    $productOptions = fetch_all($db, 'SELECT id, nome, estoque FROM produtos ORDER BY nome ASC');
    $productsTotal = (int) (fetch_scalar($db, 'SELECT COUNT(*) FROM produtos') ?: 0);
    $productsTotalPages = max(1, (int) ceil($productsTotal / $productsPerPage));
    $productsPage = min($productsPage, $productsTotalPages);
    $productsOffset = ($productsPage - 1) * $productsPerPage;
    $products = fetch_all(
        $db,
        'SELECT * FROM produtos ORDER BY criado_em DESC LIMIT ' . $productsPerPage . ' OFFSET ' . $productsOffset
    );

    $servicesTotal = (int) (fetch_scalar($db, 'SELECT COUNT(*) FROM servicos') ?: 0);
    $servicesTotalPages = max(1, (int) ceil($servicesTotal / $servicesPerPage));
    $servicesPage = min($servicesPage, $servicesTotalPages);
    $servicesOffset = ($servicesPage - 1) * $servicesPerPage;
    $services = fetch_all(
        $db,
        'SELECT * FROM servicos ORDER BY criado_em DESC LIMIT ' . $servicesPerPage . ' OFFSET ' . $servicesOffset
    );

    $clientOptions = fetch_all($db, 'SELECT id, nome FROM clientes ORDER BY nome ASC');
    $serviceOptions = fetch_all($db, 'SELECT id, nome FROM servicos ORDER BY nome ASC');

    $calendarRows = fetch_all(
        $db,
        'SELECT DATE(data_hora) AS dia, status, COUNT(*) AS total
         FROM agendamentos
         WHERE data_hora BETWEEN ? AND ?
         GROUP BY DATE(data_hora), status',
        [$monthStart, $monthEnd]
    );
    foreach ($calendarRows as $calendarRow) {
        $dayKey = (string) $calendarRow['dia'];
        $statusKey = (string) $calendarRow['status'];
        $total = (int) $calendarRow['total'];

        $appointmentCalendarCounts[$dayKey] = ($appointmentCalendarCounts[$dayKey] ?? 0) + $total;
        if (!isset($appointmentCalendarStatusCounts[$dayKey])) {
            $appointmentCalendarStatusCounts[$dayKey] = [];
        }
        $appointmentCalendarStatusCounts[$dayKey][$statusKey] = $total;
        if (array_key_exists($statusKey, $appointmentStatusTotals)) {
            $appointmentStatusTotals[$statusKey] += $total;
        }
    }

    $firstWeekday = (int) $appointmentMonthDate->format('w');
    $daysInMonth = (int) $appointmentMonthDate->format('t');
    for ($blank = 0; $blank < $firstWeekday; $blank++) {
        $appointmentCalendarCells[] = null;
    }
    for ($day = 1; $day <= $daysInMonth; $day++) {
        $dateString = $appointmentMonthDate->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
        $appointmentCalendarCells[] = [
            'date' => $dateString,
            'day' => $day,
            'count' => $appointmentCalendarCounts[$dateString] ?? 0,
            'statuses' => $appointmentCalendarStatusCounts[$dateString] ?? [],
        ];
    }

    $windowStartDate = $weekStartDate->setTime(0, 0, 0);
    $windowEndDate = $weekEndDate->setTime(23, 59, 59);
    $monthStartDate = new DateTimeImmutable($monthStart);
    $monthEndDate = new DateTimeImmutable($monthEnd);
    if ($monthStartDate < $windowStartDate) {
        $windowStartDate = $monthStartDate;
    }
    if ($monthEndDate > $windowEndDate) {
        $windowEndDate = $monthEndDate;
    }

    $dailyRows = fetch_all(
        $db,
        'SELECT a.id, a.data_hora, a.status, a.observacoes, c.nome AS cliente_nome, ' . $appointmentServiceNameExpr . ' AS servico_nome
         FROM agendamentos a
         INNER JOIN clientes c ON c.id = a.cliente_id
         LEFT JOIN servicos s ON s.id = a.servico_id' . $appointmentServiceJoin . '
         WHERE a.data_hora BETWEEN ? AND ?
         ORDER BY a.data_hora ASC',
        [$windowStartDate->format('Y-m-d H:i:s'), $windowEndDate->format('Y-m-d H:i:s')]
    );

    foreach ($dailyRows as $dailyRow) {
        $dayKey = date('Y-m-d', strtotime((string) $dailyRow['data_hora']));
        $appointmentDailyMap[$dayKey][] = [
            'id' => (int) $dailyRow['id'],
            'time' => date('H:i', strtotime((string) $dailyRow['data_hora'])),
            'datetime_br' => date('d/m/Y H:i', strtotime((string) $dailyRow['data_hora'])),
            'status' => (string) $dailyRow['status'],
            'client' => (string) $dailyRow['cliente_nome'],
            'service' => (string) $dailyRow['servico_nome'],
            'notes' => (string) ($dailyRow['observacoes'] ?? ''),
        ];
    }
    ksort($appointmentDailyMap);

    if ($appointmentDayPanelInitial === null) {
        $today = date('Y-m-d');
        if ($appointmentView === 'week' && $today >= $appointmentWeekStart && $today <= $appointmentWeekEnd) {
            $appointmentDayPanelInitial = $today;
        } elseif ($appointmentView === 'month' && str_starts_with($today, $appointmentMonth . '-')) {
            $appointmentDayPanelInitial = $today;
        } elseif ($appointmentDailyMap !== []) {
            $appointmentDayPanelInitial = (string) array_key_first($appointmentDailyMap);
        }
    }

    $weekdayNames = [
        'Mon' => 'Seg',
        'Tue' => 'Ter',
        'Wed' => 'Qua',
        'Thu' => 'Qui',
        'Fri' => 'Sex',
        'Sat' => 'Sab',
        'Sun' => 'Dom',
    ];
    for ($offset = 0; $offset < 7; $offset++) {
        $dayDate = $weekStartDate->modify('+' . $offset . ' day');
        $dayKey = $dayDate->format('Y-m-d');
        $items = $appointmentDailyMap[$dayKey] ?? [];
        $appointmentWeekCells[] = [
            'date' => $dayKey,
            'weekday' => $weekdayNames[$dayDate->format('D')] ?? $dayDate->format('D'),
            'label' => $dayDate->format('d/m'),
            'is_today' => $dayKey === date('Y-m-d'),
            'is_selected' => $appointmentDay !== null && $dayKey === $appointmentDay,
            'count' => count($items),
            'items' => $items,
        ];
    }

    $appointmentsWhere = [];
    $appointmentsParams = [];
    if ($appointmentDay !== null) {
        $appointmentsWhere[] = 'DATE(a.data_hora) = :appointment_day';
        $appointmentsParams[':appointment_day'] = $appointmentDay;
    } elseif ($appointmentView === 'week') {
        $appointmentsWhere[] = 'a.data_hora BETWEEN :appointment_week_start AND :appointment_week_end';
        $appointmentsParams[':appointment_week_start'] = $appointmentWeekStart . ' 00:00:00';
        $appointmentsParams[':appointment_week_end'] = $appointmentWeekEnd . ' 23:59:59';
    }
    $appointmentsWhereSql = $appointmentsWhere === [] ? '' : ' WHERE ' . implode(' AND ', $appointmentsWhere);

    $appointmentsTotal = (int) (fetch_scalar(
        $db,
        'SELECT COUNT(*) FROM agendamentos a' . $appointmentsWhereSql,
        $appointmentsParams
    ) ?: 0);
    $appointmentsTotalPages = max(1, (int) ceil($appointmentsTotal / $appointmentsPerPage));
    $appointmentPage = min($appointmentPage, $appointmentsTotalPages);
    $appointmentOffset = ($appointmentPage - 1) * $appointmentsPerPage;

    $appointments = fetch_all(
        $db,
        'SELECT a.id, a.cliente_id, a.servico_id, a.data_hora, a.status, a.observacoes, c.nome AS cliente_nome, ' . $appointmentServiceNameExpr . ' AS servico_nome
         FROM agendamentos a
         INNER JOIN clientes c ON c.id = a.cliente_id
         LEFT JOIN servicos s ON s.id = a.servico_id' . $appointmentServiceJoin . $appointmentsWhereSql . '
         ORDER BY a.data_hora DESC, a.id DESC
         LIMIT ' . $appointmentsPerPage . ' OFFSET ' . $appointmentOffset,
        $appointmentsParams
    );

    $appointmentsForFinance = fetch_all(
        $db,
        'SELECT a.id, a.data_hora, c.nome AS cliente_nome, ' . $appointmentServiceNameExpr . ' AS servico_nome
         FROM agendamentos a
         INNER JOIN clientes c ON c.id = a.cliente_id
         LEFT JOIN servicos s ON s.id = a.servico_id' . $appointmentServiceJoin . '
         ORDER BY a.data_hora DESC, a.id DESC
         LIMIT 200'
    );

    $dailyMapJson = json_encode($appointmentDailyMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $appointmentDailyMapJson = is_string($dailyMapJson) ? $dailyMapJson : '{}';

    $financeWhere = [];
    $financeParams = [];
    if ($financeType !== null) {
        $financeWhere[] = 'f.tipo = :finance_type';
        $financeParams[':finance_type'] = $financeType;
    }
    if ($financeSearch !== '') {
        $financeWhere[] = "(f.descricao LIKE :finance_q OR f.categoria LIKE :finance_q OR COALESCE(" . $financeClientNameExpr . ", '') LIKE :finance_q OR COALESCE(" . ($financeSupportsPaymentMethod ? 'f.metodo_pagamento' : "''") . ", '') LIKE :finance_q)";
        $financeParams[':finance_q'] = '%' . $financeSearch . '%';
    }

    $financeWhereSql = $financeWhere === [] ? '' : ' WHERE ' . implode(' AND ', $financeWhere);

    $financeTotalSql = "SELECT COUNT(*)
        FROM financeiro f
        LEFT JOIN agendamentos a ON a.id = f.agendamento_id
        LEFT JOIN clientes c ON c.id = a.cliente_id
        " . $financeClientJoin . $financeWhereSql;

    $financeTotal = (int) (fetch_scalar($db, $financeTotalSql, $financeParams) ?: 0);
    $financeTotalPages = max(1, (int) ceil($financeTotal / $financePerPage));
    $financePage = min($financePage, $financeTotalPages);
    $financeOffset = ($financePage - 1) * $financePerPage;

    $financeRowsSql = "SELECT f.id, f.tipo, f.categoria,
            " . ($financeSupportsExpenseType ? 'f.despesa_tipo,' : "NULL AS despesa_tipo,") . "
            " . ($financeSupportsProductQuantity ? 'f.quantidade_produto,' : "NULL AS quantidade_produto,") . "
            " . ($financeSupportsPaymentMethod ? 'f.metodo_pagamento,' : "NULL AS metodo_pagamento,") . "
            f.descricao, f.valor, f.data_movimentacao,
            f.agendamento_id, f.produto_id,
            " . $financeClientNameExpr . " AS cliente_nome,
            s.nome AS servico_nome,
            p.nome AS produto_nome
        FROM financeiro f
        LEFT JOIN agendamentos a ON a.id = f.agendamento_id
        LEFT JOIN clientes c ON c.id = a.cliente_id
        " . $financeClientJoin . "
        LEFT JOIN servicos s ON s.id = a.servico_id
        LEFT JOIN produtos p ON p.id = f.produto_id
        " . $financeWhereSql . "
        ORDER BY f.data_movimentacao DESC, f.id DESC
        LIMIT " . $financePerPage . " OFFSET " . $financeOffset;

    $financeEntries = fetch_all($db, $financeRowsSql, $financeParams);

    $monthlyFinance = fetch_all(
        $db,
        "SELECT tipo, COALESCE(SUM(valor), 0) AS total
         FROM financeiro
         WHERE YEAR(data_movimentacao) = YEAR(CURDATE()) AND MONTH(data_movimentacao) = MONTH(CURDATE())
         GROUP BY tipo"
    );

    foreach ($monthlyFinance as $row) {
        $financeSummary[$row['tipo']] = (float) $row['total'];
    }
    $financeSummary['Saldo'] = $financeSummary['Receita'] - $financeSummary['Despesa'];

    $reportWhere = ['f.data_movimentacao BETWEEN :from_date AND :to_date'];
    $reportParams = [
        ':from_date' => $reportFrom,
        ':to_date' => $reportTo,
    ];

    if ($reportType !== null && in_array($reportType, ['Receita', 'Despesa'], true)) {
        $reportWhere[] = 'f.tipo = :tipo';
        $reportParams[':tipo'] = $reportType;
    }

    if ($reportCategory !== null && in_array($reportCategory, FINANCE_CATEGORIES, true)) {
        $reportWhere[] = 'f.categoria = :categoria';
        $reportParams[':categoria'] = $reportCategory;
    }

    if ($reportSearch !== '') {
        $reportWhere[] = "(f.descricao LIKE :report_q OR f.categoria LIKE :report_q OR COALESCE(" . $financeClientNameExpr . ", '') LIKE :report_q OR COALESCE(s.nome, '') LIKE :report_q OR COALESCE(p.nome, '') LIKE :report_q OR COALESCE(" . ($financeSupportsPaymentMethod ? 'f.metodo_pagamento' : "''") . ", '') LIKE :report_q)";
        $reportParams[':report_q'] = '%' . $reportSearch . '%';
    }

    $reportWhereSql = implode(' AND ', $reportWhere);

    $reportFromSql = "FROM financeiro f
        LEFT JOIN agendamentos a ON a.id = f.agendamento_id
        LEFT JOIN clientes c ON c.id = a.cliente_id
        " . $financeClientJoin . "
        LEFT JOIN servicos s ON s.id = a.servico_id
        LEFT JOIN produtos p ON p.id = f.produto_id
        WHERE " . $reportWhereSql;

    $reportCountRow = fetch_one(
        $db,
        "SELECT
            COALESCE(SUM(CASE WHEN f.tipo = 'Receita' THEN f.valor ELSE 0 END), 0) AS total_receita,
            COALESCE(SUM(CASE WHEN f.tipo = 'Despesa' THEN f.valor ELSE 0 END), 0) AS total_despesa,
            COUNT(*) AS total_linhas
         " . $reportFromSql,
        $reportParams
    );

    $reportSummary['Receita'] = (float) ($reportCountRow['total_receita'] ?? 0);
    $reportSummary['Despesa'] = (float) ($reportCountRow['total_despesa'] ?? 0);
    $reportSummary['Saldo'] = $reportSummary['Receita'] - $reportSummary['Despesa'];
    $reportSummary['Total'] = (int) ($reportCountRow['total_linhas'] ?? 0);

    $reportTotalPages = max(1, (int) ceil($reportSummary['Total'] / $reportsPerPage));
    $reportPage = min($reportPage, $reportTotalPages);
    $reportOffset = ($reportPage - 1) * $reportsPerPage;

    $reportSelectSql = "SELECT f.id, f.tipo, f.categoria,
            " . ($financeSupportsPaymentMethod ? 'f.metodo_pagamento,' : "NULL AS metodo_pagamento,") . "
            f.descricao, f.valor, f.data_movimentacao,
            " . $financeClientNameExpr . " AS cliente_nome,
            s.nome AS servico_nome,
            p.nome AS produto_nome
        " . $reportFromSql;

    $reportRowsExport = fetch_all(
        $db,
        $reportSelectSql . ' ORDER BY f.data_movimentacao DESC, f.id DESC',
        $reportParams
    );

    $reportRows = fetch_all(
        $db,
        $reportSelectSql . ' ORDER BY f.data_movimentacao DESC, f.id DESC LIMIT ' . $reportsPerPage . ' OFFSET ' . $reportOffset,
        $reportParams
    );

    $clientsPageWindow = pagination_window($clientPage, $clientsTotalPages);
    $productsPageWindow = pagination_window($productsPage, $productsTotalPages);
    $servicesPageWindow = pagination_window($servicesPage, $servicesTotalPages);
    $appointmentsPageWindow = pagination_window($appointmentPage, $appointmentsTotalPages);
    $financePageWindow = pagination_window($financePage, $financeTotalPages);
    $reportPageWindow = pagination_window($reportPage, $reportTotalPages);

    if ($viewClientId > 0) {
        $selectedClient = fetch_one($db, 'SELECT * FROM clientes WHERE id = ?', [$viewClientId]);

        if ($selectedClient !== null) {
            $selectedClientCategories = array_values(array_filter(array_map('trim', explode(',', (string) ($selectedClient['categoria'] ?? '')))));
            $decodedSocial = json_decode((string) ($selectedClient['redes_sociais'] ?? ''), true);
            $selectedClientSocial = is_array($decodedSocial) ? $decodedSocial : [];

            $treatmentNotes = fetch_all(
                $db,
                'SELECT id, data_registro, anotacao' . ($treatmentNoteSupportsPhotos ? ', fotos' : '') . ', criado_em
                 FROM historico_tratamentos
                 WHERE cliente_id = ?
                 ORDER BY data_registro DESC, id DESC',
                [$viewClientId]
            );
        } else {
            $clientViewNotFound = true;
        }
    }

    if ($editProductId > 0) {
        $editingProduct = fetch_one($db, 'SELECT * FROM produtos WHERE id = ?', [$editProductId]);
    }

    if ($editServiceId > 0) {
        $editingService = fetch_one($db, 'SELECT * FROM servicos WHERE id = ?', [$editServiceId]);
    }

    if ($editAppointmentId > 0) {
        $editingAppointment = fetch_one(
            $db,
            'SELECT a.*,
                    c.nome AS cliente_nome,
                    ' . $appointmentServiceNameExpr . ' AS servico_nome
             FROM agendamentos a
             INNER JOIN clientes c ON c.id = a.cliente_id
             LEFT JOIN servicos s ON s.id = a.servico_id' . $appointmentServiceJoin . '
             WHERE a.id = ?',
            [$editAppointmentId]
        );

        if ($editingAppointment !== null) {
            if ($appointmentSupportsMultipleServices) {
                $serviceRows = fetch_all(
                    $db,
                    'SELECT servico_id
                     FROM agendamento_servicos
                     WHERE agendamento_id = ?
                     ORDER BY ordem ASC, servico_id ASC',
                    [$editAppointmentId]
                );
                foreach ($serviceRows as $serviceRow) {
                    $serviceRefId = as_int($serviceRow['servico_id'] ?? 0);
                    if ($serviceRefId > 0) {
                        $editingAppointmentServiceIds[] = $serviceRefId;
                    }
                }
            }

            if ($editingAppointmentServiceIds === []) {
                $legacyServiceId = as_int($editingAppointment['servico_id'] ?? 0);
                if ($legacyServiceId > 0) {
                    $editingAppointmentServiceIds[] = $legacyServiceId;
                }
            }
        }
    }

    if ($editFinanceId > 0) {
        $editingFinance = fetch_one(
            $db,
            'SELECT f.* FROM financeiro f WHERE f.id = ?',
            [$editFinanceId]
        );
    }
}

$pageTitle = match ($page) {
    'clients' => 'Clientes',
    'products' => 'Produtos',
    'services' => 'Servicos',
    'appointments' => 'Agendamentos',
    'finance' => 'Financeiro',
    'reports' => 'Relatorios',
    default => 'Dashboard',
};

if ($page === 'reports' && $reportExport !== null) {
    if ($reportExport === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="relatorio_financeiro_' . date('Ymd_His') . '.csv"');

        $output = fopen('php://output', 'w');
        if ($output !== false) {
            fputcsv($output, ['Data', 'Tipo', 'Categoria', 'Metodo de pagamento', 'Descricao', 'Valor', 'Cliente', 'Servico', 'Produto'], ';');
            foreach ($reportRowsExport as $row) {
                fputcsv($output, [
                    date('d/m/Y', strtotime((string) $row['data_movimentacao'])),
                    (string) $row['tipo'],
                    (string) $row['categoria'],
                    (string) ($row['metodo_pagamento'] ?? ''),
                    (string) $row['descricao'],
                    number_format((float) $row['valor'], 2, ',', '.'),
                    (string) ($row['cliente_nome'] ?? ''),
                    (string) ($row['servico_nome'] ?? ''),
                    (string) ($row['produto_nome'] ?? ''),
                ], ';');
            }
            fclose($output);
        }
        exit;
    }

    if ($reportExport === 'excel') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="relatorio_financeiro_' . date('Ymd_His') . '.xls"');

        echo "<table border='1'>";
        echo '<tr><th>Data</th><th>Tipo</th><th>Categoria</th><th>Metodo de pagamento</th><th>Descricao</th><th>Valor</th><th>Cliente</th><th>Servico</th><th>Produto</th></tr>';
        foreach ($reportRowsExport as $row) {
            echo '<tr>';
            echo '<td>' . e(date('d/m/Y', strtotime((string) $row['data_movimentacao']))) . '</td>';
            echo '<td>' . e((string) $row['tipo']) . '</td>';
            echo '<td>' . e((string) $row['categoria']) . '</td>';
            echo '<td>' . e((string) ($row['metodo_pagamento'] ?? '')) . '</td>';
            echo '<td>' . e((string) $row['descricao']) . '</td>';
            echo '<td>' . e(number_format((float) $row['valor'], 2, ',', '.')) . '</td>';
            echo '<td>' . e((string) ($row['cliente_nome'] ?? '')) . '</td>';
            echo '<td>' . e((string) ($row['servico_nome'] ?? '')) . '</td>';
            echo '<td>' . e((string) ($row['produto_nome'] ?? '')) . '</td>';
            echo '</tr>';
        }
        echo '</table>';
        exit;
    }

    if ($reportExport === 'pdf') {
        $autoloadPath = __DIR__ . '/vendor/autoload.php';
        if (!is_file($autoloadPath)) {
            set_flash('danger', 'Dompdf nao encontrado. Execute composer install.');
            redirect_to(['page' => 'reports']);
        }

        require_once $autoloadPath;

        if (!class_exists('Dompdf\\Dompdf')) {
            set_flash('danger', 'Biblioteca Dompdf indisponivel.');
            redirect_to(['page' => 'reports']);
        }

        ob_start();
?>
        <html lang="pt-br">

        <head>
            <meta charset="UTF-8">
            <style>
                body {
                    font-family: DejaVu Sans, Arial, sans-serif;
                    color: #1f2517;
                    margin: 20px;
                }

                h1 {
                    margin-bottom: 8px;
                    font-size: 20px;
                }

                .meta {
                    color: #5b6651;
                    font-size: 12px;
                    margin-bottom: 14px;
                }

                .kpis {
                    margin-bottom: 14px;
                }

                .kpi {
                    display: inline-block;
                    border: 1px solid #cfd8bd;
                    border-radius: 6px;
                    padding: 7px 9px;
                    margin-right: 8px;
                    margin-bottom: 6px;
                    min-width: 110px;
                }

                table {
                    border-collapse: collapse;
                    width: 100%;
                    font-size: 11px;
                }

                th,
                td {
                    border: 1px solid #d6dfc8;
                    padding: 6px;
                    text-align: left;
                    vertical-align: top;
                }

                th {
                    background: #eff4e4;
                }
            </style>
        </head>

        <body>
            <h1>ERP Helena - Relatorio Financeiro</h1>
            <p class="meta">Periodo: <?= e(date('d/m/Y', strtotime($reportFrom))) ?> ate <?= e(date('d/m/Y', strtotime($reportTo))) ?> | Gerado em <?= e(date('d/m/Y H:i')) ?></p>
            <div class="kpis">
                <div class="kpi"><strong>Receitas</strong><br><?= e(money((float) $reportSummary['Receita'])) ?></div>
                <div class="kpi"><strong>Despesas</strong><br><?= e(money((float) $reportSummary['Despesa'])) ?></div>
                <div class="kpi"><strong>Saldo</strong><br><?= e(money((float) $reportSummary['Saldo'])) ?></div>
                <div class="kpi"><strong>Registros</strong><br><?= e((string) $reportSummary['Total']) ?></div>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>Data</th>
                        <th>Tipo</th>
                        <th>Categoria</th>
                        <th>Metodo</th>
                        <th>Descricao</th>
                        <th>Valor</th>
                        <th>Referencia</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($reportRowsExport === []): ?>
                        <tr>
                            <td colspan="7">Nenhum registro para os filtros selecionados.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($reportRowsExport as $row): ?>
                            <?php
                            $references = [];
                            if (!empty($row['cliente_nome'])) {
                                $references[] = 'Cliente: ' . $row['cliente_nome'];
                            }
                            if (!empty($row['servico_nome'])) {
                                $references[] = 'Servico: ' . $row['servico_nome'];
                            }
                            if (!empty($row['produto_nome'])) {
                                $references[] = 'Produto: ' . $row['produto_nome'];
                            }
                            ?>
                            <tr>
                                <td><?= e(date('d/m/Y', strtotime((string) $row['data_movimentacao']))) ?></td>
                                <td><?= e((string) $row['tipo']) ?></td>
                                <td><?= e((string) $row['categoria']) ?></td>
                                <td><?= e((string) ($row['metodo_pagamento'] ?? '-')) ?></td>
                                <td><?= e((string) $row['descricao']) ?></td>
                                <td><?= e(money((float) $row['valor'])) ?></td>
                                <td><?= e(implode(' | ', $references)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </body>

        </html>
<?php
        $html = (string) ob_get_clean();

        $options = new Dompdf\Options();
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="relatorio_financeiro_' . date('Ymd_His') . '.pdf"');
        echo $dompdf->output();
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ERP Helena | <?= e($pageTitle) ?></title>
    <script>
        (function() {
            try {
                if (localStorage.getItem('erpHelenaSidebarCollapsed') === '1') {
                    document.documentElement.classList.add('sidebar-collapsed');
                }
            } catch (error) {
                // no-op
            }
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Fraunces:opsz,wght@9..144,500;9..144,700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="assets/css/style.css" rel="stylesheet">
</head>

<body>
    <div class="shape shape-one"></div>
    <div class="shape shape-two"></div>
    <div class="sidebar-overlay" data-sidebar-overlay></div>
    <div class="container-fluid" style="padding-left: 0px !important; padding-right: 0px !important;">
        <div class="app-shell">
            <aside class="sidebar" id="appSidebar">
                <div class="brand-wrap">
                    <div class="brand-logo">
                        <img src="assets/img/logoHelena.jpeg" alt="Logo Helena">
                    </div>
                    <div>
                        <p class="brand-subtitle">Painel administrativo</p>
                        <h1 class="brand-title">ERP Helena</h1>
                    </div>
                    <button type="button" class="icon-btn d-lg-none ms-auto" data-sidebar-toggle aria-label="Fechar menu">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>

                <nav class="mt-4">
                    <a class="menu-link <?= $page === 'dashboard' ? 'active' : '' ?>" href="index.php?page=dashboard"><i class="fa-solid fa-chart-pie"></i> <span>Dashboard</span></a>
                    <a class="menu-link <?= $page === 'clients' ? 'active' : '' ?>" href="index.php?page=clients"><i class="fa-solid fa-users"></i> <span>Clientes</span></a>
                    <a class="menu-link <?= $page === 'appointments' ? 'active' : '' ?>" href="index.php?page=appointments"><i class="fa-regular fa-calendar-check"></i> <span>Agendamentos</span></a>
                    <a class="menu-link <?= $page === 'finance' ? 'active' : '' ?>" href="index.php?page=finance"><i class="fa-solid fa-wallet"></i> <span>Financeiro</span></a>
                    <a class="menu-link <?= $page === 'products' ? 'active' : '' ?>" href="index.php?page=products"><i class="fa-solid fa-box-open"></i> <span>Produtos</span></a>
                    <a class="menu-link <?= $page === 'services' ? 'active' : '' ?>" href="index.php?page=services"><i class="fa-solid fa-spa"></i> <span>Servicos</span></a>
                    <a class="menu-link <?= $page === 'reports' ? 'active' : '' ?>" href="index.php?page=reports"><i class="fa-solid fa-chart-column"></i> <span>Relatorios</span></a>
                </nav>
            </aside>

            <main class="content-area">
                <div class="content-header">
                    <div>
                        <p class="header-kicker">Helena Cabeleireira</p>
                        <h2><?= e($pageTitle) ?></h2>
                    </div>
                    <div class="header-actions">
                        <button type="button" class="icon-btn" data-sidebar-toggle aria-label="Alternar menu lateral">
                            <i class="fa-solid fa-bars-staggered"></i>
                        </button>
                        <div class="date-pill">
                            <i class="fa-regular fa-calendar"></i>
                            <?= e(date('d/m/Y')) ?>
                        </div>
                    </div>
                </div>

                <?php if ($dbError !== null): ?>
                    <div class="alert alert-danger mb-4"><?= e($dbError) ?></div>
                <?php endif; ?>

                <?php if ($schemaWarning !== null): ?>
                    <div class="alert alert-warning mb-4"><?= e($schemaWarning) ?></div>
                <?php endif; ?>

                <?php if ($flash !== null): ?>
                    <div class="alert alert-<?= e($flash['type']) ?> mb-4" data-auto-hide="true" data-auto-hide-ms="3000"><?= e($flash['message']) ?></div>
                <?php endif; ?>

                <?php if ($page === 'dashboard'): ?>
                    <div class="row g-3 mb-4 fade-up">
                        <div class="col-12 col-sm-6 col-xl-3">
                            <article class="metric-card">
                                <p>Agendamentos hoje</p>
                                <h3><?= e((string) $stats['appointments_today']) ?></h3>
                                <i class="fa-regular fa-calendar-check"></i>
                            </article>
                        </div>
                        <div class="col-12 col-sm-6 col-xl-3">
                            <article class="metric-card">
                                <p>Receita do mes</p>
                                <h3><?= e(money((float) $stats['revenue_month'])) ?></h3>
                                <i class="fa-solid fa-arrow-trend-up"></i>
                            </article>
                        </div>
                        <div class="col-12 col-sm-6 col-xl-3">
                            <article class="metric-card">
                                <p>Despesas do mes</p>
                                <h3><?= e(money((float) $stats['expense_month'])) ?></h3>
                                <i class="fa-solid fa-arrow-trend-down"></i>
                            </article>
                        </div>
                        <div class="col-12 col-sm-6 col-xl-3">
                            <article class="metric-card">
                                <p>Total de clientes</p>
                                <h3><?= e((string) $stats['clients_total']) ?></h3>
                                <i class="fa-solid fa-users"></i>
                            </article>
                        </div>
                    </div>

                    <div class="row g-3 fade-up delayed">
                        <div class="col-12 col-xl-8">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Proximos agendamentos</h3>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Data e hora</th>
                                                <th>Cliente</th>
                                                <th>Servico</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($upcomingAppointments === []): ?>
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-4">Sem agendamentos futuros.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($upcomingAppointments as $item): ?>
                                                    <tr>
                                                        <td><?= e(date('d/m/Y H:i', strtotime((string) $item['data_hora']))) ?></td>
                                                        <td><?= e((string) $item['cliente_nome']) ?></td>
                                                        <td><?= e((string) $item['servico_nome']) ?></td>
                                                        <td><span class="status-pill"><?= e((string) $item['status']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        </div>

                        <div class="col-12 col-xl-4">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Saldo do mes</h3>
                                </div>
                                <div class="balance-box <?= $stats['balance_month'] < 0 ? 'negative' : 'positive' ?>">
                                    <p>Resultado atual</p>
                                    <h4><?= e(money((float) $stats['balance_month'])) ?></h4>
                                </div>
                                <p class="small text-muted mb-0">Este bloco cruza automaticamente receitas e despesas cadastradas no modulo financeiro.</p>
                            </section>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($page === 'clients'): ?>
                    <?php
                    $clientListCloseParams = $clientListParams;
                    $clientListCloseParams['page'] = 'clients';
                    ?>
                    <?php if ($clientViewNotFound): ?>
                        <div class="alert alert-warning">Nao foi possivel localizar a ficha solicitada.</div>
                    <?php endif; ?>

                    <?php if ($selectedClient !== null): ?>
                        <section class="panel-card fade-up" id="client-record">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                <div>
                                    <p class="header-kicker mb-1">Ficha em destaque</p>
                                    <h3 class="mb-0"><?= e((string) $selectedClient['nome']) ?></h3>
                                    <small class="text-muted">Telefone: <?= e((string) $selectedClient['telefone']) ?></small>
                                </div>
                                <a href="index.php?<?= e(http_build_query($clientListCloseParams)) ?>" class="btn btn-sm btn-outline-danger">Fechar ficha</a>
                            </div>
                        </section>

                        <div class="row g-3 mt-1 mb-3 fade-up delayed">
                            <div class="col-12 col-xl-7">
                                <section class="panel-card">
                                    <div class="panel-head d-flex justify-content-between align-items-center">
                                        <h3>Ficha do cliente</h3>
                                        <span class="badge text-bg-light">#<?= e((string) $selectedClient['id']) ?></span>
                                    </div>

                                    <div class="client-avatar-wrap mb-3">
                                        <?php if (!empty($selectedClient['foto_url'])): ?>
                                            <img src="<?= e((string) $selectedClient['foto_url']) ?>" alt="Foto de <?= e((string) $selectedClient['nome']) ?>" class="client-avatar">
                                        <?php else: ?>
                                            <div class="client-avatar placeholder"><i class="fa-regular fa-user"></i></div>
                                        <?php endif; ?>
                                    </div>

                                    <form method="post" enctype="multipart/form-data" class="vstack gap-2" data-client-form>
                                        <input type="hidden" name="action" value="update_client">
                                        <input type="hidden" name="id" value="<?= e((string) $selectedClient['id']) ?>">
                                        <input type="hidden" name="current_foto_url" value="<?= e((string) ($selectedClient['foto_url'] ?? '')) ?>">
                                        <input type="hidden" name="return_query" value="<?= e($clientReturnQuery) ?>">

                                        <div class="row g-2">
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">Nome *</label>
                                                <input type="text" class="form-control" name="nome" value="<?= e((string) $selectedClient['nome']) ?>" required>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">Telefone *</label>
                                                <input type="text" class="form-control" name="telefone" data-mask="phone" value="<?= e((string) $selectedClient['telefone']) ?>" required>
                                            </div>
                                        </div>

                                        <label class="form-label mb-0">Endereco</label>
                                        <input type="text" class="form-control" name="endereco" value="<?= e((string) ($selectedClient['endereco'] ?? '')) ?>">

                                        <div class="row g-2">
                                            <div class="col-md-4">
                                                <label class="form-label mb-0">CPF</label>
                                                <input type="text" class="form-control" name="cpf" data-mask="cpf" value="<?= e((string) ($selectedClient['cpf'] ?? '')) ?>">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label mb-0">Nascimento</label>
                                                <input type="date" class="form-control" name="data_nascimento" value="<?= e((string) ($selectedClient['data_nascimento'] ?? '')) ?>">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label mb-0">Profissao</label>
                                                <input type="text" class="form-control" name="profissao" value="<?= e((string) ($selectedClient['profissao'] ?? '')) ?>">
                                            </div>
                                        </div>

                                        <label class="form-label mb-0">Categoria</label>
                                        <div class="category-list">
                                            <?php foreach (CLIENT_CATEGORIES as $category): ?>
                                                <label>
                                                    <input type="checkbox" name="categoria[]" value="<?= e($category) ?>" <?= in_array($category, $selectedClientCategories, true) ? 'checked' : '' ?>>
                                                    <?= e($category) ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>

                                        <label class="form-label mb-0">Descricao</label>
                                        <textarea class="form-control" name="descricao" rows="2"><?= e((string) ($selectedClient['descricao'] ?? '')) ?></textarea>

                                        <div class="row g-2">
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">Instagram</label>
                                                <input type="text" class="form-control" name="instagram" value="<?= e((string) ($selectedClientSocial['instagram'] ?? '')) ?>">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">Facebook</label>
                                                <input type="text" class="form-control" name="facebook" value="<?= e((string) ($selectedClientSocial['facebook'] ?? '')) ?>">
                                            </div>
                                        </div>

                                        <div class="row g-2">
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">TikTok</label>
                                                <input type="text" class="form-control" name="tiktok" value="<?= e((string) ($selectedClientSocial['tiktok'] ?? '')) ?>">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label mb-0">WhatsApp</label>
                                                <input type="text" class="form-control" name="whatsapp" data-mask="phone" value="<?= e((string) ($selectedClientSocial['whatsapp'] ?? '')) ?>">
                                            </div>
                                        </div>

                                        <label class="form-label mb-0">Nova foto</label>
                                        <input type="file" class="form-control" name="foto" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">

                                        <?php if (!empty($selectedClient['foto_url'])): ?>
                                            <label class="d-flex align-items-center gap-2 small text-muted mt-1">
                                                <input type="checkbox" name="remove_foto" value="1"> Remover foto atual
                                            </label>
                                        <?php endif; ?>

                                        <button type="submit" class="btn btn-olive mt-2">Atualizar ficha</button>
                                    </form>
                                </section>
                            </div>

                            <div class="col-12 col-xl-5">
                                <section class="panel-card mb-3">
                                    <div class="panel-head">
                                        <h3>Acompanhamento de tratamento</h3>
                                    </div>

                                    <form method="post" enctype="multipart/form-data" class="vstack gap-2">
                                        <input type="hidden" name="action" value="add_treatment_note">
                                        <input type="hidden" name="client_id" value="<?= e((string) $selectedClient['id']) ?>">
                                        <input type="hidden" name="return_query" value="<?= e($clientReturnQuery) ?>">

                                        <label class="form-label mb-0">Data do registro</label>
                                        <input type="date" class="form-control" name="data_registro" value="<?= e(date('Y-m-d')) ?>">

                                        <label class="form-label mb-0">Anotacao *</label>
                                        <textarea class="form-control" name="anotacao" rows="4" required></textarea>

                                        <label class="form-label mb-0">Foto da evolucao (opcional)</label>
                                        <input type="file" class="form-control" name="foto_tratamento" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                        <small class="text-muted">Envie uma foto por anotacao (maximo 4MB).</small>

                                        <button type="submit" class="btn btn-olive">Adicionar anotacao</button>
                                    </form>
                                </section>

                                <section class="panel-card">
                                    <div class="panel-head">
                                        <h3>Historico</h3>
                                    </div>

                                    <?php if ($treatmentNotes === []): ?>
                                        <p class="text-muted mb-0">Nenhuma anotacao registrada para este cliente.</p>
                                    <?php else: ?>
                                        <div class="history-list">
                                            <?php foreach ($treatmentNotes as $note): ?>
                                                <?php $notePhotos = $treatmentNoteSupportsPhotos ? parse_treatment_note_photos(nullable_string($note['fotos'] ?? null)) : []; ?>
                                                <article class="history-item">
                                                    <div class="d-flex justify-content-between align-items-start gap-2">
                                                        <div>
                                                            <p class="history-date"><?= e(date('d/m/Y', strtotime((string) $note['data_registro']))) ?></p>
                                                            <p class="history-text"><?= nl2br(e((string) $note['anotacao'])) ?></p>
                                                            <?php if ($notePhotos !== []): ?>
                                                                <div class="history-photos">
                                                                    <?php foreach ($notePhotos as $photo): ?>
                                                                        <a href="<?= e($photo) ?>" target="_blank" rel="noopener">
                                                                            <img src="<?= e($photo) ?>" class="history-photo" alt="Foto da anotacao de tratamento">
                                                                        </a>
                                                                    <?php endforeach; ?>
                                                                </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <form method="post" onsubmit="return confirm('Excluir anotacao?')">
                                                            <input type="hidden" name="action" value="delete_treatment_note">
                                                            <input type="hidden" name="note_id" value="<?= e((string) $note['id']) ?>">
                                                            <input type="hidden" name="client_id" value="<?= e((string) $selectedClient['id']) ?>">
                                                            <input type="hidden" name="return_query" value="<?= e($clientReturnQuery) ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-regular fa-trash-can"></i></button>
                                                        </form>
                                                    </div>
                                                </article>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </section>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="row g-3 fade-up">
                        <div class="col-12 col-xl-5">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Novo cliente</h3>
                                </div>
                                <form method="post" enctype="multipart/form-data" class="vstack gap-2" data-client-form>
                                    <input type="hidden" name="action" value="create_client">
                                    <input type="hidden" name="return_query" value="<?= e($clientReturnQuery) ?>">

                                    <label class="form-label mb-0">Nome *</label>
                                    <input type="text" class="form-control" name="nome" required>

                                    <label class="form-label mb-0">Telefone *</label>
                                    <input type="text" class="form-control" name="telefone" data-mask="phone" required>

                                    <label class="form-label mb-0">Endereco</label>
                                    <input type="text" class="form-control" name="endereco">

                                    <div class="row g-2">
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">CPF</label>
                                            <input type="text" class="form-control" name="cpf" data-mask="cpf">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">Nascimento</label>
                                            <input type="date" class="form-control" name="data_nascimento">
                                        </div>
                                    </div>

                                    <label class="form-label mb-0">Profissao</label>
                                    <input type="text" class="form-control" name="profissao">

                                    <label class="form-label mb-0">Categoria</label>
                                    <div class="category-list">
                                        <?php foreach (CLIENT_CATEGORIES as $category): ?>
                                            <label><input type="checkbox" name="categoria[]" value="<?= e($category) ?>"> <?= e($category) ?></label>
                                        <?php endforeach; ?>
                                    </div>

                                    <label class="form-label mb-0">Descricao para desambiguacao</label>
                                    <textarea class="form-control" name="descricao" rows="2"></textarea>

                                    <label class="form-label mb-0">Instagram</label>
                                    <input type="text" class="form-control" name="instagram" placeholder="@usuario">

                                    <div class="row g-2">
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">Facebook</label>
                                            <input type="text" class="form-control" name="facebook">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">TikTok</label>
                                            <input type="text" class="form-control" name="tiktok">
                                        </div>
                                    </div>

                                    <label class="form-label mb-0">WhatsApp</label>
                                    <input type="text" class="form-control" name="whatsapp" data-mask="phone">

                                    <label class="form-label mb-0">Foto do cliente</label>
                                    <input type="file" class="form-control" name="foto" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">

                                    <button type="submit" class="btn btn-olive mt-2">Salvar cliente</button>
                                </form>
                            </section>
                        </div>

                        <div class="col-12 col-xl-7">
                            <section class="panel-card">
                                <div class="panel-head d-flex justify-content-between align-items-center">
                                    <h3>Clientes cadastrados</h3>
                                    <span class="badge text-bg-light"><?= e((string) $clientsTotal) ?> registros</span>
                                </div>

                                <form method="get" class="row g-2 align-items-end mb-3">
                                    <input type="hidden" name="page" value="clients">
                                    <?php if ($selectedClient !== null): ?>
                                        <input type="hidden" name="view" value="<?= e((string) $selectedClient['id']) ?>">
                                    <?php endif; ?>
                                    <div class="col-12 col-md-10">
                                        <label class="form-label mb-0">Buscar por nome, telefone ou CPF</label>
                                        <input type="text" class="form-control" name="client_q" value="<?= e($clientSearch) ?>" placeholder="Ex: Maria, 1199999..., 123.456...">
                                    </div>
                                    <div class="col-12 col-md-2 d-grid">
                                        <button type="submit" class="btn btn-olive">Buscar</button>
                                    </div>
                                </form>

                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Nome</th>
                                                <th>Telefone</th>
                                                <th>Categoria</th>
                                                <th class="text-end">Acoes</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($clients === []): ?>
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-4">Nenhum cliente cadastrado.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($clients as $client): ?>
                                                    <tr class="<?= $selectedClient !== null && (int) $selectedClient['id'] === (int) $client['id'] ? 'row-selected' : '' ?>">
                                                        <td><?= e((string) $client['nome']) ?></td>
                                                        <td><?= e((string) $client['telefone']) ?></td>
                                                        <td><?= e((string) ($client['categoria'] ?? '-')) ?></td>
                                                        <td class="text-end table-actions">
                                                            <?php
                                                            $profileLinkParams = ['page' => 'clients', 'view' => (int) $client['id']];
                                                            if ($clientSearch !== '') {
                                                                $profileLinkParams['client_q'] = $clientSearch;
                                                            }
                                                            if ($clientPage > 1) {
                                                                $profileLinkParams['client_page'] = $clientPage;
                                                            }
                                                            ?>
                                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($profileLinkParams)) ?>#client-record">Ficha</a>
                                                            <form method="post" onsubmit="return confirm('Excluir cliente?')">
                                                                <input type="hidden" name="action" value="delete_client">
                                                                <input type="hidden" name="id" value="<?= e((string) $client['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($clientReturnQuery) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php if ($clientsTotalPages > 1): ?>
                                    <?php
                                    $clientBaseParams = ['page' => 'clients'];
                                    if ($clientSearch !== '') {
                                        $clientBaseParams['client_q'] = $clientSearch;
                                    }
                                    if ($selectedClient !== null) {
                                        $clientBaseParams['view'] = (int) $selectedClient['id'];
                                    }
                                    $clientPrevParams = $clientBaseParams;
                                    $clientPrevParams['client_page'] = max(1, $clientPage - 1);
                                    $clientNextParams = $clientBaseParams;
                                    $clientNextParams['client_page'] = min($clientsTotalPages, $clientPage + 1);
                                    ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= $clientPage <= 1 ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($clientPrevParams)) ?><?= $selectedClient !== null ? '#client-record' : '' ?>">Anterior</a>
                                            </li>

                                            <?php foreach ($clientsPageWindow as $i): ?>
                                                <?php $clientBaseParams['client_page'] = $i; ?>
                                                <li class="page-item <?= $i === $clientPage ? 'active' : '' ?>">
                                                    <a class="page-link" href="index.php?<?= e(http_build_query($clientBaseParams)) ?><?= $selectedClient !== null ? '#client-record' : '' ?>"><?= e((string) $i) ?></a>
                                                </li>
                                            <?php endforeach; ?>

                                            <li class="page-item <?= $clientPage >= $clientsTotalPages ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($clientNextParams)) ?><?= $selectedClient !== null ? '#client-record' : '' ?>">Proxima</a>
                                            </li>
                                        </ul>
                                    </nav>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>


                <?php endif; ?>

                <?php if ($page === 'products'): ?>
                    <div class="row g-3 fade-up">
                        <div class="col-12 col-xl-4">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3><?= $editingProduct !== null ? 'Editar produto' : 'Novo produto' ?></h3>
                                </div>
                                <?php $productCancelParams = $productActionParams; ?>
                                <form method="post" class="vstack gap-2">
                                    <input type="hidden" name="action" value="<?= $editingProduct !== null ? 'update_product' : 'create_product' ?>">
                                    <?php if ($editingProduct !== null): ?>
                                        <input type="hidden" name="id" value="<?= e((string) $editingProduct['id']) ?>">
                                    <?php endif; ?>
                                    <input type="hidden" name="return_query" value="<?= e($productActionReturnQuery) ?>">

                                    <label class="form-label mb-0">Nome *</label>
                                    <input type="text" class="form-control" name="nome" required value="<?= e((string) ($editingProduct['nome'] ?? '')) ?>">

                                    <label class="form-label mb-0">Marca</label>
                                    <input type="text" class="form-control" name="marca" value="<?= e((string) ($editingProduct['marca'] ?? '')) ?>">

                                    <label class="form-label mb-0">Descricao</label>
                                    <textarea class="form-control" name="descricao" rows="3"><?= e((string) ($editingProduct['descricao'] ?? '')) ?></textarea>

                                    <label class="form-label mb-0">Preco *</label>
                                    <input type="number" class="form-control" step="0.01" min="0.01" name="preco" required value="<?= e((string) ($editingProduct['preco'] ?? '')) ?>">

                                    <label class="form-label mb-0">Estoque</label>
                                    <input type="number" class="form-control" min="0" name="estoque" value="<?= e((string) ($editingProduct['estoque'] ?? '0')) ?>">

                                    <div class="d-flex gap-2 mt-2">
                                        <button type="submit" class="btn btn-olive flex-fill"><?= $editingProduct !== null ? 'Atualizar' : 'Salvar' ?></button>
                                        <?php if ($editingProduct !== null): ?>
                                            <a href="index.php?<?= e(http_build_query($productCancelParams)) ?>" class="btn btn-outline-secondary">Cancelar</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </section>
                        </div>

                        <div class="col-12 col-xl-8">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Lista de produtos</h3>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Nome</th>
                                                <th>Marca</th>
                                                <th>Preco</th>
                                                <th>Estoque</th>
                                                <th class="text-end">Acoes</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($products === []): ?>
                                                <tr>
                                                    <td colspan="5" class="text-center text-muted py-4">Nenhum produto cadastrado.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($products as $product): ?>
                                                    <tr>
                                                        <td><?= e((string) $product['nome']) ?></td>
                                                        <td><?= e((string) ($product['marca'] ?? '-')) ?></td>
                                                        <td><?= e(money((float) $product['preco'])) ?></td>
                                                        <td><?= e((string) $product['estoque']) ?></td>
                                                        <td class="text-end table-actions">
                                                            <?php
                                                            $productEditParams = $productActionParams;
                                                            $productEditParams['edit_product'] = (string) $product['id'];
                                                            ?>
                                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($productEditParams)) ?>">Editar</a>
                                                            <form method="post" onsubmit="return confirm('Excluir produto?')">
                                                                <input type="hidden" name="action" value="delete_product">
                                                                <input type="hidden" name="id" value="<?= e((string) $product['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($productReturnQuery) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php if ($productsTotalPages > 1): ?>
                                    <?php
                                    $productsBaseParams = ['page' => 'products'];
                                    $productsPrevParams = $productsBaseParams;
                                    $productsPrevParams['products_page'] = max(1, $productsPage - 1);
                                    $productsNextParams = $productsBaseParams;
                                    $productsNextParams['products_page'] = min($productsTotalPages, $productsPage + 1);
                                    ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= $productsPage <= 1 ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($productsPrevParams)) ?>">Anterior</a>
                                            </li>

                                            <?php foreach ($productsPageWindow as $i): ?>
                                                <?php $productsBaseParams['products_page'] = $i; ?>
                                                <li class="page-item <?= $i === $productsPage ? 'active' : '' ?>">
                                                    <a class="page-link" href="index.php?<?= e(http_build_query($productsBaseParams)) ?>"><?= e((string) $i) ?></a>
                                                </li>
                                            <?php endforeach; ?>

                                            <li class="page-item <?= $productsPage >= $productsTotalPages ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($productsNextParams)) ?>">Proxima</a>
                                            </li>
                                        </ul>
                                    </nav>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($page === 'services'): ?>
                    <div class="row g-3 fade-up">
                        <div class="col-12 col-xl-4">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3><?= $editingService !== null ? 'Editar servico' : 'Novo servico' ?></h3>
                                </div>
                                <?php $serviceCancelParams = $serviceActionParams; ?>
                                <form method="post" class="vstack gap-2">
                                    <input type="hidden" name="action" value="<?= $editingService !== null ? 'update_service' : 'create_service' ?>">
                                    <?php if ($editingService !== null): ?>
                                        <input type="hidden" name="id" value="<?= e((string) $editingService['id']) ?>">
                                    <?php endif; ?>
                                    <input type="hidden" name="return_query" value="<?= e($serviceActionReturnQuery) ?>">

                                    <label class="form-label mb-0">Nome *</label>
                                    <input type="text" class="form-control" name="nome" required value="<?= e((string) ($editingService['nome'] ?? '')) ?>">

                                    <label class="form-label mb-0">Descricao</label>
                                    <textarea class="form-control" name="descricao" rows="3"><?= e((string) ($editingService['descricao'] ?? '')) ?></textarea>

                                    <label class="form-label mb-0">Preco *</label>
                                    <input type="number" class="form-control" step="0.01" min="0.01" name="preco" required value="<?= e((string) ($editingService['preco'] ?? '')) ?>">

                                    <label class="form-label mb-0">Duracao (minutos) *</label>
                                    <input type="number" class="form-control" min="1" name="duracao_minutos" required value="<?= e((string) ($editingService['duracao_minutos'] ?? '60')) ?>">

                                    <div class="d-flex gap-2 mt-2">
                                        <button type="submit" class="btn btn-olive flex-fill"><?= $editingService !== null ? 'Atualizar' : 'Salvar' ?></button>
                                        <?php if ($editingService !== null): ?>
                                            <a href="index.php?<?= e(http_build_query($serviceCancelParams)) ?>" class="btn btn-outline-secondary">Cancelar</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </section>
                        </div>

                        <div class="col-12 col-xl-8">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Lista de servicos</h3>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Nome</th>
                                                <th>Preco</th>
                                                <th>Duracao</th>
                                                <th class="text-end">Acoes</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($services === []): ?>
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-4">Nenhum servico cadastrado.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($services as $service): ?>
                                                    <tr>
                                                        <td><?= e((string) $service['nome']) ?></td>
                                                        <td><?= e(money((float) $service['preco'])) ?></td>
                                                        <td><?= e((string) $service['duracao_minutos']) ?> min</td>
                                                        <td class="text-end table-actions">
                                                            <?php
                                                            $serviceEditParams = $serviceActionParams;
                                                            $serviceEditParams['edit_service'] = (string) $service['id'];
                                                            ?>
                                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($serviceEditParams)) ?>">Editar</a>
                                                            <form method="post" onsubmit="return confirm('Excluir servico?')">
                                                                <input type="hidden" name="action" value="delete_service">
                                                                <input type="hidden" name="id" value="<?= e((string) $service['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($serviceReturnQuery) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php if ($servicesTotalPages > 1): ?>
                                    <?php
                                    $servicesBaseParams = ['page' => 'services'];
                                    $servicesPrevParams = $servicesBaseParams;
                                    $servicesPrevParams['services_page'] = max(1, $servicesPage - 1);
                                    $servicesNextParams = $servicesBaseParams;
                                    $servicesNextParams['services_page'] = min($servicesTotalPages, $servicesPage + 1);
                                    ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= $servicesPage <= 1 ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($servicesPrevParams)) ?>">Anterior</a>
                                            </li>

                                            <?php foreach ($servicesPageWindow as $i): ?>
                                                <?php $servicesBaseParams['services_page'] = $i; ?>
                                                <li class="page-item <?= $i === $servicesPage ? 'active' : '' ?>">
                                                    <a class="page-link" href="index.php?<?= e(http_build_query($servicesBaseParams)) ?>"><?= e((string) $i) ?></a>
                                                </li>
                                            <?php endforeach; ?>

                                            <li class="page-item <?= $servicesPage >= $servicesTotalPages ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($servicesNextParams)) ?>">Proxima</a>
                                            </li>
                                        </ul>
                                    </nav>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($page === 'appointments'): ?>
                    <div class="row g-3 fade-up">
                        <div class="col-12 col-xl-4">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3><?= $editingAppointment !== null ? 'Editar agendamento' : 'Novo agendamento' ?></h3>
                                </div>
                                <?php
                                $appointmentFormAction = $editingAppointment !== null ? 'update_appointment' : 'create_appointment';
                                $appointmentSelectedClient = as_int($editingAppointment['cliente_id'] ?? 0);
                                $appointmentSelectedStatus = (string) ($editingAppointment['status'] ?? 'Agendado');
                                $appointmentSelectedNotes = (string) ($editingAppointment['observacoes'] ?? '');
                                $appointmentSelectedDateTime = '';
                                if ($editingAppointment !== null && !empty($editingAppointment['data_hora'])) {
                                    $appointmentSelectedDateTime = date('Y-m-d\TH:i', strtotime((string) $editingAppointment['data_hora']));
                                }
                                $appointmentSelectedServices = $editingAppointmentServiceIds;
                                $appointmentCancelParams = $appointmentActionParams;
                                ?>
                                <form method="post" class="vstack gap-2">
                                    <input type="hidden" name="action" value="<?= e($appointmentFormAction) ?>">
                                    <?php if ($editingAppointment !== null): ?>
                                        <input type="hidden" name="id" value="<?= e((string) $editingAppointment['id']) ?>">
                                    <?php endif; ?>
                                    <input type="hidden" name="return_query" value="<?= e($appointmentActionReturnQuery) ?>">

                                    <label class="form-label mb-0">Cliente *</label>
                                    <select name="cliente_id" class="form-select" required>
                                        <option value="">Selecione</option>
                                        <?php foreach ($clientOptions as $client): ?>
                                            <option value="<?= e((string) $client['id']) ?>" <?= $appointmentSelectedClient === (int) $client['id'] ? 'selected' : '' ?>><?= e((string) $client['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <label class="form-label mb-0">Servicos *</label>
                                    <select name="servico_ids[]" class="form-select" size="6" multiple required>
                                        <?php foreach ($serviceOptions as $service): ?>
                                            <option value="<?= e((string) $service['id']) ?>" <?= in_array((int) $service['id'], $appointmentSelectedServices, true) ? 'selected' : '' ?>><?= e((string) $service['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">Selecione um ou mais servicos (Ctrl/Cmd + clique para multiplos).</small>

                                    <label class="form-label mb-0">Data e hora *</label>
                                    <input type="datetime-local" class="form-control" name="data_hora" required value="<?= e($appointmentSelectedDateTime) ?>">

                                    <label class="form-label mb-0">Status</label>
                                    <select name="status" class="form-select">
                                        <?php foreach (APPOINTMENT_STATUSES as $status): ?>
                                            <option value="<?= e($status) ?>" <?= $appointmentSelectedStatus === $status ? 'selected' : '' ?>><?= e($status) ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <label class="form-label mb-0">Observacoes</label>
                                    <textarea class="form-control" name="observacoes" rows="3"><?= e($appointmentSelectedNotes) ?></textarea>

                                    <?php if ($editingAppointment === null): ?>
                                        <label class="form-label mb-0">Repetir a cada quantos dias</label>
                                        <input type="number" class="form-control" min="0" max="3650" name="repeat_interval_days" value="0" data-repeat-interval>
                                        <small class="text-muted">Use 0 para nao repetir. Ex: 7 para semanal, 15 para quinzenal.</small>

                                        <div data-repeat-mode-row>
                                            <label class="form-label mb-0">Tipo de repeticao</label>
                                            <select name="repeat_mode" class="form-select" data-repeat-mode>
                                                <option value="count">Quantidade de sessoes</option>
                                                <option value="permanent">Sempre (limitado automaticamente)</option>
                                            </select>
                                        </div>

                                        <div data-repeat-count-row>
                                            <label class="form-label mb-0">Quantidade de sessoes</label>
                                            <input type="number" class="form-control" name="repeat_count" min="1" max="<?= e((string) APPOINTMENT_PERMANENT_LIMIT) ?>" value="3" data-repeat-count>
                                            <small class="text-muted">Em modo sempre, o sistema gera <?= e((string) APPOINTMENT_PERMANENT_LIMIT) ?> sessoes futuras por vez.</small>
                                        </div>
                                    <?php else: ?>
                                        <small class="text-muted">Recorrencia so esta disponivel na criacao de agendamento.</small>
                                    <?php endif; ?>

                                    <div class="d-flex gap-2 mt-2">
                                        <button type="submit" class="btn btn-olive flex-fill"><?= $editingAppointment !== null ? 'Atualizar agendamento' : 'Salvar agendamento' ?></button>
                                        <?php if ($editingAppointment !== null): ?>
                                            <a href="index.php?<?= e(http_build_query($appointmentCancelParams)) ?>" class="btn btn-outline-secondary">Cancelar</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </section>
                        </div>

                        <div class="col-12 col-xl-8">
                            <?php
                            $weekLabels = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sab'];
                            $monthViewParams = ['page' => 'appointments', 'appointment_view' => 'month', 'appointment_month' => $appointmentMonth];
                            $weekViewParams = ['page' => 'appointments', 'appointment_view' => 'week', 'appointment_month' => $appointmentMonth, 'appointment_week' => $appointmentWeekStart];
                            if ($appointmentDay !== null) {
                                $monthViewParams['appointment_day'] = $appointmentDay;
                                $weekViewParams['appointment_day'] = $appointmentDay;
                            }

                            $appointmentPrevParams = ['page' => 'appointments', 'appointment_view' => 'month', 'appointment_month' => $appointmentMonthPrev];
                            $appointmentNextParams = ['page' => 'appointments', 'appointment_view' => 'month', 'appointment_month' => $appointmentMonthNext];
                            $appointmentWeekPrevParams = ['page' => 'appointments', 'appointment_view' => 'week', 'appointment_month' => $appointmentMonth, 'appointment_week' => $appointmentWeekPrev];
                            $appointmentWeekNextParams = ['page' => 'appointments', 'appointment_view' => 'week', 'appointment_month' => $appointmentMonth, 'appointment_week' => $appointmentWeekNext];

                            $appointmentClearDayParams = ['page' => 'appointments', 'appointment_view' => $appointmentView, 'appointment_month' => $appointmentMonth];
                            if ($appointmentView === 'week') {
                                $appointmentClearDayParams['appointment_week'] = $appointmentWeekStart;
                            }

                            $statusClassMap = [
                                'Agendado' => 'status-agendado',
                                'Concluído' => 'status-concluido',
                                'Cancelado' => 'status-cancelado',
                            ];

                            $agendaLabel = '';
                            if ($appointmentDay !== null) {
                                $agendaLabel = '- ' . date('d/m/Y', strtotime($appointmentDay));
                            } elseif ($appointmentView === 'week') {
                                $agendaLabel = '- Semana ' . $appointmentWeekLabel;
                            }
                            ?>
                            <section class="panel-card mb-3 appointment-board" data-appointment-board>
                                <div class="panel-head panel-head-spread">
                                    <h3>Calendario de agendamentos</h3>
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Modo do calendario">
                                        <a href="index.php?<?= e(http_build_query($monthViewParams)) ?>" class="btn btn-outline-secondary <?= $appointmentView === 'month' ? 'active' : '' ?>">Mensal</a>
                                        <a href="index.php?<?= e(http_build_query($weekViewParams)) ?>" class="btn btn-outline-secondary <?= $appointmentView === 'week' ? 'active' : '' ?>">Semanal</a>
                                    </div>
                                </div>

                                <div class="appointment-toolbar mb-3">
                                    <?php if ($appointmentView === 'month'): ?>
                                        <div class="calendar-nav">
                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($appointmentPrevParams)) ?>">
                                                <i class="fa-solid fa-chevron-left"></i>
                                            </a>
                                            <span class="calendar-month-label"><?= e($appointmentMonthLabel) ?></span>
                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($appointmentNextParams)) ?>">
                                                <i class="fa-solid fa-chevron-right"></i>
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <div class="calendar-nav">
                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($appointmentWeekPrevParams)) ?>">
                                                <i class="fa-solid fa-chevron-left"></i>
                                            </a>
                                            <span class="calendar-month-label">Semana <?= e($appointmentWeekLabel) ?></span>
                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($appointmentWeekNextParams)) ?>">
                                                <i class="fa-solid fa-chevron-right"></i>
                                            </a>
                                        </div>
                                    <?php endif; ?>

                                    <div class="calendar-legend">
                                        <?php foreach (APPOINTMENT_STATUSES as $statusLabel): ?>
                                            <?php $statusClass = $statusClassMap[$statusLabel] ?? ''; ?>
                                            <span class="legend-item">
                                                <span class="status-dot <?= e($statusClass) ?>"></span>
                                                <?= e($statusLabel) ?> (<?= e((string) ($appointmentStatusTotals[$statusLabel] ?? 0)) ?>)
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <?php if ($appointmentDay !== null): ?>
                                    <div class="alert alert-light border small mb-3 d-flex justify-content-between align-items-center">
                                        <span>Filtro ativo: <?= e(date('d/m/Y', strtotime($appointmentDay))) ?></span>
                                        <a class="btn btn-sm btn-outline-secondary" data-appointment-clear-day href="index.php?<?= e(http_build_query($appointmentClearDayParams)) ?>">Limpar filtro do dia</a>
                                    </div>
                                <?php endif; ?>

                                <?php if ($appointmentView === 'month'): ?>
                                    <div class="appointment-calendar" role="grid" aria-label="Calendario de agendamentos">
                                        <?php foreach ($weekLabels as $weekLabel): ?>
                                            <div class="appointment-calendar-weekday"><?= e($weekLabel) ?></div>
                                        <?php endforeach; ?>

                                        <?php foreach ($appointmentCalendarCells as $cell): ?>
                                            <?php if ($cell === null): ?>
                                                <div class="appointment-calendar-day empty" aria-hidden="true"></div>
                                            <?php else: ?>
                                                <?php
                                                $dayParams = [
                                                    'page' => 'appointments',
                                                    'appointment_view' => 'month',
                                                    'appointment_month' => $appointmentMonth,
                                                    'appointment_day' => $cell['date'],
                                                ];
                                                $dayClasses = ['appointment-calendar-day', 'appointment-day-filter'];
                                                if ($cell['date'] === date('Y-m-d')) {
                                                    $dayClasses[] = 'is-today';
                                                }
                                                if ($appointmentDay !== null && $cell['date'] === $appointmentDay) {
                                                    $dayClasses[] = 'is-selected';
                                                }
                                                if ((int) $cell['count'] > 0) {
                                                    $dayClasses[] = 'has-items';
                                                }
                                                ?>
                                                <a class="<?= e(implode(' ', $dayClasses)) ?>" data-day-date="<?= e($cell['date']) ?>" href="index.php?<?= e(http_build_query($dayParams)) ?>" aria-label="Dia <?= e((string) $cell['day']) ?> com <?= e((string) $cell['count']) ?> agendamento(s)">
                                                    <span class="day-number"><?= e((string) $cell['day']) ?></span>
                                                    <?php if ((int) $cell['count'] > 0): ?>
                                                        <span class="day-count"><?= e((string) $cell['count']) ?></span>
                                                        <span class="day-status-track">
                                                            <?php foreach (APPOINTMENT_STATUSES as $statusLabel): ?>
                                                                <?php if ((int) (($cell['statuses'][$statusLabel] ?? 0)) > 0): ?>
                                                                    <span class="status-dot <?= e($statusClassMap[$statusLabel] ?? '') ?>" title="<?= e($statusLabel) ?>"></span>
                                                                <?php endif; ?>
                                                            <?php endforeach; ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </a>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="appointment-week-timeline" aria-label="Agenda semanal">
                                        <?php foreach ($appointmentWeekCells as $weekCell): ?>
                                            <?php
                                            $weekDayParams = [
                                                'page' => 'appointments',
                                                'appointment_view' => 'week',
                                                'appointment_month' => $appointmentMonth,
                                                'appointment_week' => $appointmentWeekStart,
                                                'appointment_day' => $weekCell['date'],
                                            ];
                                            $weekDayClasses = ['week-day-column'];
                                            if ($weekCell['is_today']) {
                                                $weekDayClasses[] = 'is-today';
                                            }
                                            if ($weekCell['is_selected']) {
                                                $weekDayClasses[] = 'is-selected';
                                            }
                                            ?>
                                            <article class="<?= e(implode(' ', $weekDayClasses)) ?>">
                                                <a class="week-day-head appointment-day-filter" data-day-date="<?= e((string) $weekCell['date']) ?>" href="index.php?<?= e(http_build_query($weekDayParams)) ?>">
                                                    <span><?= e((string) $weekCell['weekday']) ?></span>
                                                    <strong><?= e((string) $weekCell['label']) ?></strong>
                                                    <small><?= e((string) $weekCell['count']) ?> agendamento(s)</small>
                                                </a>

                                                <div class="week-day-items">
                                                    <?php if ($weekCell['items'] === []): ?>
                                                        <p class="text-muted small mb-0">Sem agenda</p>
                                                    <?php else: ?>
                                                        <?php
                                                        $shiftBuckets = [
                                                            'manha' => [],
                                                            'tarde' => [],
                                                            'noite' => [],
                                                        ];
                                                        foreach ($weekCell['items'] as $item) {
                                                            $hour = (int) substr((string) $item['time'], 0, 2);
                                                            $shiftKey = $hour < 12 ? 'manha' : ($hour < 18 ? 'tarde' : 'noite');
                                                            $shiftBuckets[$shiftKey][] = $item;
                                                        }
                                                        $shiftLabels = [
                                                            'manha' => 'Manha',
                                                            'tarde' => 'Tarde',
                                                            'noite' => 'Noite',
                                                        ];
                                                        ?>

                                                        <?php foreach ($shiftLabels as $shiftKey => $shiftLabel): ?>
                                                            <?php $shiftItems = $shiftBuckets[$shiftKey]; ?>
                                                            <?php if ($shiftItems === []): ?>
                                                                <?php continue; ?>
                                                            <?php endif; ?>

                                                            <div class="week-shift-group">
                                                                <p class="week-shift-title"><?= e($shiftLabel) ?> <span>(<?= e((string) count($shiftItems)) ?>)</span></p>
                                                                <ul class="list-unstyled mb-0">
                                                                    <?php foreach (array_slice($shiftItems, 0, 3) as $item): ?>
                                                                        <?php $itemStatusClass = $statusClassMap[$item['status']] ?? ''; ?>
                                                                        <li>
                                                                            <span class="status-dot <?= e($itemStatusClass) ?>"></span>
                                                                            <strong><?= e((string) $item['time']) ?></strong>
                                                                            <span><?= e((string) $item['client']) ?></span>
                                                                        </li>
                                                                    <?php endforeach; ?>
                                                                </ul>
                                                                <?php if (count($shiftItems) > 3): ?>
                                                                    <small class="text-muted">+<?= e((string) (count($shiftItems) - 3)) ?> restante(s)</small>
                                                                <?php endif; ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </section>

                            <section id="appointment-day-panel" class="panel-card mb-3 appointment-day-panel" data-appointment-day-panel data-selected-date="<?= e((string) ($appointmentDayPanelInitial ?? '')) ?>" data-appointment-month="<?= e($appointmentMonth) ?>" data-appointment-view="<?= e($appointmentView) ?>" data-appointment-week="<?= e($appointmentWeekStart) ?>">
                                <div class="panel-head panel-head-spread">
                                    <h3>Agenda lateral do dia</h3>
                                    <span class="text-muted small" data-day-count-label>Selecione um dia</span>
                                </div>
                                <p class="text-muted mb-0" data-day-empty>Escolha um dia no calendario para ver os atendimentos sem recarregar.</p>
                                <ul class="list-unstyled mb-0 d-none" data-day-list></ul>
                            </section>

                            <script id="appointments-day-map" type="application/json">
                                <?= str_replace('</', '<\\/', $appointmentDailyMapJson) ?>
                            </script>

                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Agenda de servicos <?= e($agendaLabel) ?></h3>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Data/Hora</th>
                                                <th>Cliente</th>
                                                <th>Servico</th>
                                                <th>Status</th>
                                                <th class="text-end">Acoes</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($appointments === []): ?>
                                                <tr>
                                                    <td colspan="5" class="text-center text-muted py-4">Nenhum agendamento encontrado para os filtros atuais.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($appointments as $appointment): ?>
                                                    <?php
                                                    $appointmentEditParams = $appointmentActionParams;
                                                    $appointmentEditParams['edit_appointment'] = (string) $appointment['id'];
                                                    $isEditingAppointment = $editingAppointment !== null && (int) $editingAppointment['id'] === (int) $appointment['id'];
                                                    ?>
                                                    <tr class="<?= $isEditingAppointment ? 'row-selected' : '' ?>">
                                                        <td><?= e(date('d/m/Y H:i', strtotime((string) $appointment['data_hora']))) ?></td>
                                                        <td><?= e((string) $appointment['cliente_nome']) ?></td>
                                                        <td><?= e((string) $appointment['servico_nome']) ?></td>
                                                        <td>
                                                            <form method="post" class="d-flex gap-2">
                                                                <input type="hidden" name="action" value="update_appointment_status">
                                                                <input type="hidden" name="id" value="<?= e((string) $appointment['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($appointmentActionReturnQuery) ?>">
                                                                <select name="status" class="form-select form-select-sm">
                                                                    <?php foreach (APPOINTMENT_STATUSES as $status): ?>
                                                                        <option value="<?= e($status) ?>" <?= $status === $appointment['status'] ? 'selected' : '' ?>><?= e($status) ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                                <button type="submit" class="btn btn-sm btn-outline-secondary">OK</button>
                                                            </form>
                                                        </td>
                                                        <td class="text-end table-actions">
                                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($appointmentEditParams)) ?>">Editar</a>
                                                            <form method="post" onsubmit="return confirm('Excluir agendamento?')">
                                                                <input type="hidden" name="action" value="delete_appointment">
                                                                <input type="hidden" name="id" value="<?= e((string) $appointment['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($appointmentActionReturnQuery) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php if ($appointmentsTotalPages > 1): ?>
                                    <?php
                                    $appointmentsBaseParams = [
                                        'page' => 'appointments',
                                        'appointment_view' => $appointmentView,
                                        'appointment_month' => $appointmentMonth,
                                    ];
                                    if ($appointmentView === 'week') {
                                        $appointmentsBaseParams['appointment_week'] = $appointmentWeekStart;
                                    }
                                    if ($appointmentDay !== null) {
                                        $appointmentsBaseParams['appointment_day'] = $appointmentDay;
                                    }

                                    $appointmentsPrevParams = $appointmentsBaseParams;
                                    $appointmentsPrevParams['appointment_page'] = max(1, $appointmentPage - 1);
                                    $appointmentsNextParams = $appointmentsBaseParams;
                                    $appointmentsNextParams['appointment_page'] = min($appointmentsTotalPages, $appointmentPage + 1);
                                    ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= $appointmentPage <= 1 ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($appointmentsPrevParams)) ?>">Anterior</a>
                                            </li>

                                            <?php foreach ($appointmentsPageWindow as $i): ?>
                                                <?php $appointmentsBaseParams['appointment_page'] = $i; ?>
                                                <li class="page-item <?= $i === $appointmentPage ? 'active' : '' ?>">
                                                    <a class="page-link" href="index.php?<?= e(http_build_query($appointmentsBaseParams)) ?>"><?= e((string) $i) ?></a>
                                                </li>
                                            <?php endforeach; ?>

                                            <li class="page-item <?= $appointmentPage >= $appointmentsTotalPages ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($appointmentsNextParams)) ?>">Proxima</a>
                                            </li>
                                        </ul>
                                    </nav>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($page === 'finance'): ?>
                    <div class="row g-3 mb-3 fade-up">
                        <div class="col-12 col-md-4">
                            <article class="metric-card compact">
                                <p>Receitas (mes)</p>
                                <h3><?= e(money((float) $financeSummary['Receita'])) ?></h3>
                            </article>
                        </div>
                        <div class="col-12 col-md-4">
                            <article class="metric-card compact">
                                <p>Despesas (mes)</p>
                                <h3><?= e(money((float) $financeSummary['Despesa'])) ?></h3>
                            </article>
                        </div>
                        <div class="col-12 col-md-4">
                            <article class="metric-card compact <?= $financeSummary['Saldo'] < 0 ? 'neg' : '' ?>">
                                <p>Saldo (mes)</p>
                                <h3><?= e(money((float) $financeSummary['Saldo'])) ?></h3>
                            </article>
                        </div>
                    </div>

                    <div class="row g-3 fade-up delayed">
                        <div class="col-12 col-xl-4">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3><?= $editingFinance !== null ? 'Editar lancamento' : 'Novo lancamento' ?></h3>
                                </div>
                                <?php
                                $financeFormAction = $editingFinance !== null ? 'update_finance' : 'create_finance';
                                $financeSelectedTipo = (string) ($editingFinance['tipo'] ?? 'Receita');
                                $financeSelectedCategoria = (string) ($editingFinance['categoria'] ?? FINANCE_CATEGORIES[0]);
                                $financeSelectedDespesaTipo = (string) ($editingFinance['despesa_tipo'] ?? '');
                                $financeSelectedDescricao = (string) ($editingFinance['descricao'] ?? '');
                                $financeSelectedValor = (string) ($editingFinance['valor'] ?? '');
                                $financeSelectedPaymentMethod = (string) ($editingFinance['metodo_pagamento'] ?? '');
                                $financeSelectedData = (string) ($editingFinance['data_movimentacao'] ?? date('Y-m-d'));
                                $financeSelectedAppointment = as_int($editingFinance['agendamento_id'] ?? 0);
                                $financeSelectedProduct = as_int($editingFinance['produto_id'] ?? 0);
                                $financeSelectedProductQty = max(1, as_int($editingFinance['quantidade_produto'] ?? 1));
                                $financeSelectedClient = as_int($editingFinance['client_id'] ?? 0);
                                $financeCancelParams = $financeActionParams;
                                ?>
                                <form method="post" class="vstack gap-2">
                                    <input type="hidden" name="action" value="<?= e($financeFormAction) ?>">
                                    <?php if ($editingFinance !== null): ?>
                                        <input type="hidden" name="id" value="<?= e((string) $editingFinance['id']) ?>">
                                    <?php endif; ?>
                                    <input type="hidden" name="return_query" value="<?= e($financeActionReturnQuery) ?>">

                                    <label class="form-label mb-0">Tipo *</label>
                                    <select name="tipo" class="form-select" required data-finance-type>
                                        <option value="Receita" <?= $financeSelectedTipo === 'Receita' ? 'selected' : '' ?>>Receita</option>
                                        <option value="Despesa" <?= $financeSelectedTipo === 'Despesa' ? 'selected' : '' ?>>Despesa</option>
                                    </select>

                                    <label class="form-label mb-0">Categoria *</label>
                                    <select name="categoria" class="form-select" required>
                                        <?php foreach (FINANCE_CATEGORIES as $category): ?>
                                            <option value="<?= e($category) ?>" <?= $financeSelectedCategoria === $category ? 'selected' : '' ?>><?= e($category) ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <div data-expense-type-row>
                                        <label class="form-label mb-0">Tipo da despesa</label>
                                        <select name="despesa_tipo" class="form-select" <?= $financeSupportsExpenseType ? '' : 'disabled' ?>>
                                            <option value="">Selecione</option>
                                            <?php foreach (FINANCE_EXPENSE_TYPES as $expenseType): ?>
                                                <option value="<?= e($expenseType) ?>" <?= $financeSelectedDespesaTipo === $expenseType ? 'selected' : '' ?>><?= e($expenseType) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if (!$financeSupportsExpenseType): ?>
                                            <small class="text-muted">Campo indisponivel ate aplicar o SQL atualizado.</small>
                                        <?php endif; ?>
                                    </div>

                                    <label class="form-label mb-0">Descricao *</label>
                                    <input type="text" class="form-control" name="descricao" required value="<?= e($financeSelectedDescricao) ?>">

                                    <div class="row g-2">
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">Valor *</label>
                                            <input type="number" class="form-control" step="0.01" min="0.01" name="valor" required value="<?= e($financeSelectedValor) ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label mb-0">Data *</label>
                                            <input type="date" class="form-control" name="data_movimentacao" value="<?= e($financeSelectedData) ?>" required>
                                        </div>
                                    </div>

                                    <label class="form-label mb-0">Metodo de pagamento</label>
                                    <select name="metodo_pagamento" class="form-select" <?= $financeSupportsPaymentMethod ? '' : 'disabled' ?>>
                                        <option value="">Selecione</option>
                                        <?php foreach (FINANCE_PAYMENT_METHODS as $method): ?>
                                            <option value="<?= e($method) ?>" <?= $financeSelectedPaymentMethod === $method ? 'selected' : '' ?>><?= e($method) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (!$financeSupportsPaymentMethod): ?>
                                        <small class="text-muted">Campo indisponivel ate aplicar o SQL atualizado.</small>
                                    <?php endif; ?>

                                    <label class="form-label mb-0">Vincular ao agendamento (opcional)</label>
                                    <select name="agendamento_id" class="form-select">
                                        <option value="">Nao vincular</option>
                                        <?php foreach ($appointmentsForFinance as $appointment): ?>
                                            <option value="<?= e((string) $appointment['id']) ?>" <?= $financeSelectedAppointment === (int) $appointment['id'] ? 'selected' : '' ?>>
                                                #<?= e((string) $appointment['id']) ?> - <?= e((string) $appointment['cliente_nome']) ?> - <?= e((string) $appointment['servico_nome']) ?> (<?= e(date('d/m H:i', strtotime((string) $appointment['data_hora']))) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <label class="form-label mb-0">Vincular ao produto (opcional)</label>
                                    <select name="produto_id" class="form-select" data-product-link-select>
                                        <option value="">Nao vincular</option>
                                        <?php foreach ($productOptions as $product): ?>
                                            <option value="<?= e((string) $product['id']) ?>" <?= $financeSelectedProduct === (int) $product['id'] ? 'selected' : '' ?>>#<?= e((string) $product['id']) ?> - <?= e((string) $product['nome']) ?> (Estoque: <?= e((string) $product['estoque']) ?>)</option>
                                        <?php endforeach; ?>
                                    </select>

                                    <div data-product-qty-row>
                                        <label class="form-label mb-0">Quantidade de produtos</label>
                                        <input type="number" class="form-control" min="1" name="quantidade_produto" value="<?= e((string) $financeSelectedProductQty) ?>" <?= $financeSupportsProductQuantity ? '' : 'disabled' ?>>
                                        <?php if (!$financeSupportsProductQuantity): ?>
                                            <small class="text-muted">Campo indisponivel ate aplicar o SQL atualizado.</small>
                                        <?php endif; ?>
                                    </div>

                                    <label class="form-label mb-0">Vincular ao cliente (opcional)</label>
                                    <select name="client_id" class="form-select" <?= $financeSupportsClientLink ? '' : 'disabled' ?>>
                                        <option value="">Nao vincular</option>
                                        <?php foreach ($clientOptions as $client): ?>
                                            <option value="<?= e((string) $client['id']) ?>" <?= $financeSelectedClient === (int) $client['id'] ? 'selected' : '' ?>>#<?= e((string) $client['id']) ?> - <?= e((string) $client['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (!$financeSupportsClientLink): ?>
                                        <small class="text-muted">Vinculo direto com cliente indisponivel ate aplicar o SQL atualizado.</small>
                                    <?php endif; ?>

                                    <div class="d-flex gap-2 mt-2">
                                        <button type="submit" class="btn btn-olive flex-fill"><?= $editingFinance !== null ? 'Atualizar lancamento' : 'Salvar lancamento' ?></button>
                                        <?php if ($editingFinance !== null): ?>
                                            <a href="index.php?<?= e(http_build_query($financeCancelParams)) ?>" class="btn btn-outline-secondary">Cancelar</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </section>
                        </div>

                        <div class="col-12 col-xl-8">
                            <section class="panel-card">
                                <div class="panel-head">
                                    <h3>Historico financeiro</h3>
                                </div>

                                <form method="get" class="row g-2 align-items-end mb-3">
                                    <input type="hidden" name="page" value="finance">
                                    <div class="col-12 col-md-6">
                                        <label class="form-label mb-0">Buscar</label>
                                        <input type="text" class="form-control" name="finance_q" value="<?= e($financeSearch) ?>" placeholder="Descricao, categoria ou cliente">
                                    </div>
                                    <div class="col-12 col-md-3">
                                        <label class="form-label mb-0">Tipo</label>
                                        <select class="form-select" name="finance_type">
                                            <option value="">Todos</option>
                                            <option value="Receita" <?= $financeType === 'Receita' ? 'selected' : '' ?>>Receita</option>
                                            <option value="Despesa" <?= $financeType === 'Despesa' ? 'selected' : '' ?>>Despesa</option>
                                        </select>
                                    </div>
                                    <div class="col-12 col-md-3 d-grid">
                                        <button type="submit" class="btn btn-olive">Filtrar</button>
                                    </div>
                                </form>

                                <div class="table-responsive">
                                    <table class="table table-theme align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Data</th>
                                                <th>Tipo</th>
                                                <th>Categoria</th>
                                                <th>Tipo da despesa</th>
                                                <th>Metodo</th>
                                                <th>Descricao</th>
                                                <th>Valor</th>
                                                <th class="text-end">Acoes</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($financeEntries === []): ?>
                                                <tr>
                                                    <td colspan="8" class="text-center text-muted py-4">Nenhum lancamento financeiro.</td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($financeEntries as $entry): ?>
                                                    <?php
                                                    $extra = [];
                                                    if (!empty($entry['cliente_nome'])) {
                                                        $extra[] = 'Cliente: ' . $entry['cliente_nome'];
                                                    }
                                                    if (!empty($entry['servico_nome'])) {
                                                        $extra[] = 'Servico: ' . $entry['servico_nome'];
                                                    }
                                                    if (!empty($entry['produto_nome'])) {
                                                        $extra[] = 'Produto: ' . $entry['produto_nome'];
                                                    }
                                                    if ((int) ($entry['quantidade_produto'] ?? 0) > 0) {
                                                        $extra[] = 'Qtd: ' . (string) $entry['quantidade_produto'];
                                                    }

                                                    $financeEditParams = $financeActionParams;
                                                    $financeEditParams['edit_finance'] = (string) $entry['id'];
                                                    $isEditingEntry = $editingFinance !== null && (int) $editingFinance['id'] === (int) $entry['id'];
                                                    ?>
                                                    <tr class="<?= $isEditingEntry ? 'row-selected' : '' ?>">
                                                        <td><?= e(date('d/m/Y', strtotime((string) $entry['data_movimentacao']))) ?></td>
                                                        <td>
                                                            <span class="status-pill <?= $entry['tipo'] === 'Despesa' ? 'danger' : 'success' ?>">
                                                                <?= e((string) $entry['tipo']) ?>
                                                            </span>
                                                        </td>
                                                        <td><?= e((string) $entry['categoria']) ?></td>
                                                        <td><?= $entry['tipo'] === 'Despesa' ? e((string) ($entry['despesa_tipo'] ?? '-')) : '-' ?></td>
                                                        <td><?= e((string) ($entry['metodo_pagamento'] ?? '-')) ?></td>
                                                        <td>
                                                            <div><?= e((string) $entry['descricao']) ?></div>
                                                            <?php if ($extra !== []): ?>
                                                                <small class="text-muted"><?= e(implode(' | ', $extra)) ?></small>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td><?= e(money((float) $entry['valor'])) ?></td>
                                                        <td class="text-end table-actions">
                                                            <a class="btn btn-sm btn-outline-secondary" href="index.php?<?= e(http_build_query($financeEditParams)) ?>">Editar</a>
                                                            <form method="post" onsubmit="return confirm('Excluir lancamento?')">
                                                                <input type="hidden" name="action" value="delete_finance">
                                                                <input type="hidden" name="id" value="<?= e((string) $entry['id']) ?>">
                                                                <input type="hidden" name="return_query" value="<?= e($financeReturnQuery) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <?php if ($financeTotalPages > 1): ?>
                                    <?php
                                    $financeBaseParams = ['page' => 'finance'];
                                    if ($financeSearch !== '') {
                                        $financeBaseParams['finance_q'] = $financeSearch;
                                    }
                                    if ($financeType !== null) {
                                        $financeBaseParams['finance_type'] = $financeType;
                                    }
                                    $financePrevParams = $financeBaseParams;
                                    $financePrevParams['finance_page'] = max(1, $financePage - 1);
                                    $financeNextParams = $financeBaseParams;
                                    $financeNextParams['finance_page'] = min($financeTotalPages, $financePage + 1);
                                    ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?= $financePage <= 1 ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($financePrevParams)) ?>">Anterior</a>
                                            </li>

                                            <?php foreach ($financePageWindow as $i): ?>
                                                <?php $financeBaseParams['finance_page'] = $i; ?>
                                                <li class="page-item <?= $i === $financePage ? 'active' : '' ?>">
                                                    <a class="page-link" href="index.php?<?= e(http_build_query($financeBaseParams)) ?>"><?= e((string) $i) ?></a>
                                                </li>
                                            <?php endforeach; ?>

                                            <li class="page-item <?= $financePage >= $financeTotalPages ? 'disabled' : '' ?>">
                                                <a class="page-link" href="index.php?<?= e(http_build_query($financeNextParams)) ?>">Proxima</a>
                                            </li>
                                        </ul>
                                    </nav>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($page === 'reports'): ?>
                    <?php
                    $baseFilter = [
                        'page' => 'reports',
                        'from' => $reportFrom,
                        'to' => $reportTo,
                    ];
                    if ($reportType !== null) {
                        $baseFilter['tipo'] = $reportType;
                    }
                    if ($reportCategory !== null) {
                        $baseFilter['categoria'] = $reportCategory;
                    }
                    if ($reportSearch !== '') {
                        $baseFilter['report_q'] = $reportSearch;
                    }

                    $csvLink = 'index.php?' . http_build_query($baseFilter + ['export' => 'csv']);
                    $excelLink = 'index.php?' . http_build_query($baseFilter + ['export' => 'excel']);
                    $pdfLink = 'index.php?' . http_build_query($baseFilter + ['export' => 'pdf']);
                    ?>
                    <div class="row g-3 mb-3 fade-up">
                        <div class="col-12 col-md-3">
                            <article class="metric-card compact">
                                <p>Receitas</p>
                                <h3><?= e(money((float) $reportSummary['Receita'])) ?></h3>
                            </article>
                        </div>
                        <div class="col-12 col-md-3">
                            <article class="metric-card compact">
                                <p>Despesas</p>
                                <h3><?= e(money((float) $reportSummary['Despesa'])) ?></h3>
                            </article>
                        </div>
                        <div class="col-12 col-md-3">
                            <article class="metric-card compact <?= $reportSummary['Saldo'] < 0 ? 'neg' : '' ?>">
                                <p>Saldo</p>
                                <h3><?= e(money((float) $reportSummary['Saldo'])) ?></h3>
                            </article>
                        </div>
                        <div class="col-12 col-md-3">
                            <article class="metric-card compact">
                                <p>Total de lancamentos</p>
                                <h3><?= e((string) $reportSummary['Total']) ?></h3>
                            </article>
                        </div>
                    </div>

                    <section class="panel-card fade-up delayed">
                        <div class="panel-head d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h3>Relatorio financeiro</h3>
                            <div class="d-flex gap-2">
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e($csvLink) ?>">Exportar CSV</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e($excelLink) ?>">Exportar Excel</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e($pdfLink) ?>" target="_blank" rel="noopener">Exportar PDF</a>
                            </div>
                        </div>

                        <form method="get" class="row g-2 align-items-end mb-3">
                            <input type="hidden" name="page" value="reports">

                            <div class="col-12 col-md-2">
                                <label class="form-label mb-0">De</label>
                                <input type="date" class="form-control" name="from" value="<?= e($reportFrom) ?>">
                            </div>

                            <div class="col-12 col-md-2">
                                <label class="form-label mb-0">Ate</label>
                                <input type="date" class="form-control" name="to" value="<?= e($reportTo) ?>">
                            </div>

                            <div class="col-12 col-md-2">
                                <label class="form-label mb-0">Tipo</label>
                                <select class="form-select" name="tipo">
                                    <option value="">Todos</option>
                                    <option value="Receita" <?= $reportType === 'Receita' ? 'selected' : '' ?>>Receita</option>
                                    <option value="Despesa" <?= $reportType === 'Despesa' ? 'selected' : '' ?>>Despesa</option>
                                </select>
                            </div>

                            <div class="col-12 col-md-2">
                                <label class="form-label mb-0">Categoria</label>
                                <select class="form-select" name="categoria">
                                    <option value="">Todas</option>
                                    <?php foreach (FINANCE_CATEGORIES as $category): ?>
                                        <option value="<?= e($category) ?>" <?= $reportCategory === $category ? 'selected' : '' ?>><?= e($category) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12 col-md-3">
                                <label class="form-label mb-0">Busca</label>
                                <input type="text" class="form-control" name="report_q" value="<?= e($reportSearch) ?>" placeholder="Descricao, categoria, metodo, cliente, servico ou produto">
                            </div>

                            <div class="col-12 col-md-1 d-grid">
                                <button type="submit" class="btn btn-olive">Filtrar</button>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-theme align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th>Tipo</th>
                                        <th>Categoria</th>
                                        <th>Metodo</th>
                                        <th>Descricao</th>
                                        <th>Valor</th>
                                        <th>Referencia</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($reportRows === []): ?>
                                        <tr>
                                            <td colspan="7" class="text-center text-muted py-4">Nenhum lancamento encontrado para os filtros selecionados.</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($reportRows as $row): ?>
                                            <?php
                                            $references = [];
                                            if (!empty($row['cliente_nome'])) {
                                                $references[] = 'Cliente: ' . $row['cliente_nome'];
                                            }
                                            if (!empty($row['servico_nome'])) {
                                                $references[] = 'Servico: ' . $row['servico_nome'];
                                            }
                                            if (!empty($row['produto_nome'])) {
                                                $references[] = 'Produto: ' . $row['produto_nome'];
                                            }
                                            ?>
                                            <tr>
                                                <td><?= e(date('d/m/Y', strtotime((string) $row['data_movimentacao']))) ?></td>
                                                <td><?= e((string) $row['tipo']) ?></td>
                                                <td><?= e((string) $row['categoria']) ?></td>
                                                <td><?= e((string) ($row['metodo_pagamento'] ?? '-')) ?></td>
                                                <td><?= e((string) $row['descricao']) ?></td>
                                                <td><?= e(money((float) $row['valor'])) ?></td>
                                                <td><?= e(implode(' | ', $references)) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($reportTotalPages > 1): ?>
                            <?php
                            $reportPagingBase = $baseFilter;
                            $reportPrevParams = $reportPagingBase;
                            $reportPrevParams['report_page'] = max(1, $reportPage - 1);
                            $reportNextParams = $reportPagingBase;
                            $reportNextParams['report_page'] = min($reportTotalPages, $reportPage + 1);
                            ?>
                            <nav class="mt-3">
                                <ul class="pagination pagination-sm mb-0">
                                    <li class="page-item <?= $reportPage <= 1 ? 'disabled' : '' ?>">
                                        <a class="page-link" href="index.php?<?= e(http_build_query($reportPrevParams)) ?>">Anterior</a>
                                    </li>

                                    <?php foreach ($reportPageWindow as $i): ?>
                                        <?php $reportPagingBase['report_page'] = $i; ?>
                                        <li class="page-item <?= $i === $reportPage ? 'active' : '' ?>">
                                            <a class="page-link" href="index.php?<?= e(http_build_query($reportPagingBase)) ?>"><?= e((string) $i) ?></a>
                                        </li>
                                    <?php endforeach; ?>

                                    <li class="page-item <?= $reportPage >= $reportTotalPages ? 'disabled' : '' ?>">
                                        <a class="page-link" href="index.php?<?= e(http_build_query($reportNextParams)) ?>">Proxima</a>
                                    </li>
                                </ul>
                            </nav>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/app.js"></script>
</body>

</html>