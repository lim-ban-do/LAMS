<?php
declare(strict_types=1);

/**
 * StudentRepository
 * CRUD operations, secure opaque QR token creation/rotation, and validated photo storage.
 */
class StudentRepository
{
    public const VALID_GENDERS = ['Male', 'Female', 'Other'];
    public const VALID_STATUSES = ['Active', 'Suspended', 'Inactive'];
    public const VALID_YEARS = ['Year 1', 'Year 2', 'Year 3', 'Year 4', 'Year 5', 'Postgraduate'];

    private const ALLOWED_MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    private PDO $pdo;
    private string $uploadDir;
    private string $uploadWebPath;
    private int $maxPhotoBytes;

    public function __construct(PDO $pdo, string $uploadDir, string $uploadWebPath, int $maxPhotoBytes = 2097152)
    {
        $this->pdo = $pdo;
        $this->uploadDir = rtrim($uploadDir, '/\\');
        $this->uploadWebPath = trim($uploadWebPath, '/');
        $this->maxPhotoBytes = $maxPhotoBytes;
    }

    public function generateUniqueQrToken(): string
    {
        for ($i = 0; $i < 10; $i++) {
            // Opaque high-entropy token containing zero personal student data
            $token = 'LAMS-' . strtoupper(bin2hex(random_bytes(16)));
            $stmt = $this->pdo->prepare('SELECT 1 FROM students WHERE qr_token = :token LIMIT 1');
            $stmt->execute([':token' => $token]);
            if ($stmt->fetchColumn() === false) {
                return $token;
            }
        }
        throw new RuntimeException('Unable to generate a unique QR identifier.');
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*,
                    u.id AS portal_user_id,
                    u.username AS portal_username,
                    u.email AS portal_email,
                    u.is_active AS portal_is_active,
                    (SELECT ase.id FROM access_sessions ase WHERE ase.student_id = s.id AND ase.status = 'OPEN' LIMIT 1) AS open_session_id,
                    (SELECT ase.entry_time FROM access_sessions ase WHERE ase.student_id = s.id AND ase.status = 'OPEN' LIMIT 1) AS current_entry_time
             FROM students s
             LEFT JOIN users u ON u.student_id = s.id
             WHERE s.id = :id
             LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByNumber(string $studentNumber): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM students WHERE UPPER(student_number) = UPPER(:num) LIMIT 1');
        $stmt->execute([':num' => trim($studentNumber)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $sql = "SELECT s.*,
                       u.username AS portal_username,
                       CASE WHEN EXISTS (
                           SELECT 1 FROM access_sessions ase WHERE ase.student_id = s.id AND ase.status = 'OPEN'
                       ) THEN 1 ELSE 0 END AS is_inside
                FROM students s
                LEFT JOIN users u ON u.student_id = s.id
                WHERE {$whereSql}
                ORDER BY s.created_at DESC, s.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function count(array $filters = []): int
    {
        [$whereSql, $params] = $this->buildWhere($filters);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM students s WHERE {$whereSql}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Returns status counters for filter tabs.
     *
     * @return array{all:int,Active:int,Suspended:int,Inactive:int}
     */
    public function statusCounts(): array
    {
        $counts = ['all' => 0, 'Active' => 0, 'Suspended' => 0, 'Inactive' => 0];
        $stmt = $this->pdo->query('SELECT status, COUNT(*) AS total FROM students GROUP BY status');
        foreach ($stmt->fetchAll() as $row) {
            $st = (string) $row['status'];
            $total = (int) $row['total'];
            if (array_key_exists($st, $counts)) {
                $counts[$st] = $total;
            }
            $counts['all'] += $total;
        }
        return $counts;
    }

    /**
     * Lists students not yet attached to a portal login account (plus optional currently linked student).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listUnlinked(?int $includeStudentId = null): array
    {
        if ($includeStudentId !== null && $includeStudentId > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT s.id, s.student_number, s.full_name, s.programme
                 FROM students s
                 LEFT JOIN users u ON u.student_id = s.id
                 WHERE u.id IS NULL OR s.id = :include_id
                 ORDER BY s.student_number ASC'
            );
            $stmt->execute([':include_id' => $includeStudentId]);
            return $stmt->fetchAll();
        }

        $stmt = $this->pdo->query(
            'SELECT s.id, s.student_number, s.full_name, s.programme
             FROM students s
             LEFT JOIN users u ON u.student_id = s.id
             WHERE u.id IS NULL
             ORDER BY s.student_number ASC'
        );
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, string>
     */
    public function distinctDepartments(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT department FROM students ORDER BY department ASC');
        return array_column($stmt->fetchAll(), 'department');
    }

    public function create(array $data, ?array $photoFile, int $createdByUserId): int
    {
        $clean = $this->validate($data, null);

        $photoPath = null;
        if ($photoFile !== null && ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $photoPath = $this->storePhoto($photoFile);
        }

        $qrToken = $this->generateUniqueQrToken();

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO students (
                    student_number, full_name, gender, programme, department,
                    academic_year, phone, photo_path, qr_token, status, created_by
                 ) VALUES (
                    :student_number, :full_name, :gender, :programme, :department,
                    :academic_year, :phone, :photo_path, :qr_token, :status, :created_by
                 )'
            );
            $stmt->execute([
                ':student_number' => $clean['student_number'],
                ':full_name'      => $clean['full_name'],
                ':gender'         => $clean['gender'],
                ':programme'      => $clean['programme'],
                ':department'     => $clean['department'],
                ':academic_year'  => $clean['academic_year'],
                ':phone'          => $clean['phone'],
                ':photo_path'     => $photoPath,
                ':qr_token'       => $qrToken,
                ':status'         => $clean['status'],
                ':created_by'     => $createdByUserId,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (Throwable $e) {
            if ($photoPath !== null) {
                $this->deletePhotoFile($photoPath);
            }
            throw $e;
        }
    }

    public function update(int $id, array $data, ?array $photoFile, bool $removePhoto = false): void
    {
        $existing = $this->findById($id);
        if (!$existing) {
            throw new RuntimeException('Student record was not found.');
        }

        $clean = $this->validate($data, $id);
        $oldPhoto = $existing['photo_path'] ?? null;
        $newPhoto = $oldPhoto;
        $uploadedNew = false;

        if ($removePhoto) {
            $newPhoto = null;
        }

        if ($photoFile !== null && ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $newPhoto = $this->storePhoto($photoFile);
            $uploadedNew = true;
        }

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE students
                 SET student_number = :student_number,
                     full_name = :full_name,
                     gender = :gender,
                     programme = :programme,
                     department = :department,
                     academic_year = :academic_year,
                     phone = :phone,
                     photo_path = :photo_path,
                     status = :status
                 WHERE id = :id'
            );
            $stmt->execute([
                ':student_number' => $clean['student_number'],
                ':full_name'      => $clean['full_name'],
                ':gender'         => $clean['gender'],
                ':programme'      => $clean['programme'],
                ':department'     => $clean['department'],
                ':academic_year'  => $clean['academic_year'],
                ':phone'          => $clean['phone'],
                ':photo_path'     => $newPhoto,
                ':status'         => $clean['status'],
                ':id'             => $id,
            ]);

            if (($uploadedNew || $removePhoto) && is_string($oldPhoto) && $oldPhoto !== '' && $oldPhoto !== $newPhoto) {
                $this->deletePhotoFile($oldPhoto);
            }
        } catch (Throwable $e) {
            if ($uploadedNew && is_string($newPhoto)) {
                $this->deletePhotoFile($newPhoto);
            }
            throw $e;
        }
    }

    public function updateStatus(int $id, string $status): void
    {
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid student status.');
        }

        $stmt = $this->pdo->prepare('UPDATE students SET status = :status WHERE id = :id');
        $stmt->execute([':status' => $status, ':id' => $id]);
    }

    public function regenerateQrToken(int $id): string
    {
        $newToken = $this->generateUniqueQrToken();
        $stmt = $this->pdo->prepare('UPDATE students SET qr_token = :token WHERE id = :id');
        $stmt->execute([':token' => $newToken, ':id' => $id]);
        return $newToken;
    }

    public function delete(int $id): void
    {
        $existing = $this->findById($id);
        if (!$existing) {
            throw new RuntimeException('Student record not found.');
        }

        $sessStmt = $this->pdo->prepare('SELECT COUNT(*) FROM access_sessions WHERE student_id = :id');
        $sessStmt->execute([':id' => $id]);
        if ((int) $sessStmt->fetchColumn() > 0) {
            throw new RuntimeException('Cannot delete a student with existing attendance history. Set their account status to Inactive instead.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM students WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if (!empty($existing['photo_path'])) {
            $this->deletePhotoFile((string) $existing['photo_path']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(array $data, ?int $excludeId): array
    {
        $studentNumber = strtoupper(trim((string) ($data['student_number'] ?? '')));
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $gender = trim((string) ($data['gender'] ?? ''));
        $programme = trim((string) ($data['programme'] ?? ''));
        $department = trim((string) ($data['department'] ?? ''));
        $academicYear = trim((string) ($data['academic_year'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $status = trim((string) ($data['status'] ?? 'Active'));

        if ($studentNumber === '' || preg_match('/^[A-Z0-9\/_-]{3,40}$/', $studentNumber) !== 1) {
            throw new InvalidArgumentException('Student number must be 3 to 40 characters using letters, numbers, hyphens, underscores, or slashes.');
        }
        if ($fullName === '' || mb_strlen($fullName) > 150) {
            throw new InvalidArgumentException('Student full name is required (max 150 characters).');
        }
        if (!in_array($gender, self::VALID_GENDERS, true)) {
            throw new InvalidArgumentException('Select a valid gender.');
        }
        if ($programme === '' || mb_strlen($programme) > 150) {
            throw new InvalidArgumentException('Programme of study is required (max 150 characters).');
        }
        if ($department === '' || mb_strlen($department) > 150) {
            throw new InvalidArgumentException('School or department is required (max 150 characters).');
        }
        if (!in_array($academicYear, self::VALID_YEARS, true)) {
            throw new InvalidArgumentException('Select a valid academic year.');
        }
        if ($phone !== '' && preg_match('/^[0-9+\-\s()]{6,30}$/', $phone) !== 1) {
            throw new InvalidArgumentException('Phone number contains invalid characters.');
        }
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('Select a valid account status.');
        }

        $sql = 'SELECT id FROM students WHERE UPPER(student_number) = UPPER(:num)';
        $params = [':num' => $studentNumber];
        if ($excludeId !== null) {
            $sql .= ' AND id <> :exclude_id';
            $params[':exclude_id'] = $excludeId;
        }
        $sql .= ' LIMIT 1';
        $dupStmt = $this->pdo->prepare($sql);
        $dupStmt->execute($params);
        if ($dupStmt->fetch()) {
            throw new InvalidArgumentException("Student number {$studentNumber} is already registered.");
        }

        return [
            'student_number' => $studentNumber,
            'full_name'      => $fullName,
            'gender'         => $gender,
            'programme'      => $programme,
            'department'     => $department,
            'academic_year'  => $academicYear,
            'phone'          => $phone !== '' ? $phone : null,
            'status'         => $status,
        ];
    }

    private function storePhoto(array $file): string
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Photo upload failed. Ensure the file is a valid image under 2 MB.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new InvalidArgumentException('Invalid uploaded photo file.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $this->maxPhotoBytes) {
            throw new InvalidArgumentException('Student photograph must be 2 MB or smaller.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        if (!is_string($mime) || !array_key_exists($mime, self::ALLOWED_MIME_EXT)) {
            throw new InvalidArgumentException('Only JPG, PNG, and WebP photographs are permitted.');
        }

        if (@getimagesize($tmpPath) === false) {
            throw new InvalidArgumentException('The uploaded file could not be verified as a valid image.');
        }

        if (!is_dir($this->uploadDir) && !mkdir($this->uploadDir, 0755, true) && !is_dir($this->uploadDir)) {
            throw new RuntimeException('Unable to prepare the student photo upload directory.');
        }

        $fileName = 'stu_' . bin2hex(random_bytes(16)) . '.' . self::ALLOWED_MIME_EXT[$mime];
        $destination = $this->uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new RuntimeException('Unable to save the uploaded student photograph.');
        }

        return $this->uploadWebPath . '/' . $fileName;
    }

    private function deletePhotoFile(string $relativePath): void
    {
        $baseDir = realpath($this->uploadDir);
        if ($baseDir === false) {
            return;
        }
        $fileName = basename($relativePath);
        $target = realpath($baseDir . DIRECTORY_SEPARATOR . $fileName);
        if ($target !== false && strpos($target, $baseDir . DIRECTORY_SEPARATOR) === 0 && is_file($target)) {
            @unlink($target);
        }
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function buildWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['status']) && in_array((string) $filters['status'], self::VALID_STATUSES, true)) {
            $where[] = 's.status = :status';
            $params[':status'] = (string) $filters['status'];
        }

        if (!empty($filters['department'])) {
            $where[] = 's.department = :department';
            $params[':department'] = (string) $filters['department'];
        }

        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(s.student_number LIKE :q1 OR s.full_name LIKE :q2 OR s.programme LIKE :q3 OR s.department LIKE :q4)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        return [implode(' AND ', $where), $params];
    }
}
