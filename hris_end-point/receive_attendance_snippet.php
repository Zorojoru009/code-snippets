<?php
/**
 * Attendance API (Production-Oriented Example)
 *
 * Purpose:
 * Handles batch attendance ingestion with transactional integrity,
 * strict validation, and optimized database interaction.
 *
 * Key Design Decisions:
 * - Uses database transactions to ensure atomicity (all-or-nothing inserts)
 * - Reuses prepared statements for performance in batch processing
 * - Validates all required fields to prevent inconsistent data
 * - Avoids N+1 query problems in employee retrieval via optimized JOIN
 * - Separates dependencies (PDO, API key) for testability and flexibility
 *
 * Security Considerations:
 * - Does not expose internal errors to clients
 * - Uses token-based authorization (injectable API key)
 *
 * Notes:
 * This is a simplified but production-aligned implementation focused on
 * reliability, performance, and maintainability.
 */

function fa_receive_attendance(PDO $conn)
{
    header('Content-Type: application/json');

    try {
        $rawData = file_get_contents('php://input');
        $input = json_decode($rawData, true);

        if (empty($input['attendance']) || !is_array($input['attendance'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid attendance payload']);
            return;
        }

        $attendances = $input['attendance'];

        $conn->beginTransaction();

        $stmt = $conn->prepare(
            "INSERT INTO tbl_attendance 
            (id_num, is_log, latitude, longitude, a_date, a_time, a_datetime) 
            VALUES (:id_num, :is_log, :latitude, :longitude, :a_date, :a_time, :a_datetime)"
        );

        $created = [];

        foreach ($attendances as $index => $attendance) {
            // Strict validation
            if (!isset($attendance['id_num'], $attendance['is_log'], $attendance['a_date'], $attendance['e_id'])) {
                throw new Exception("Missing required fields at index {$index}");
            }

            $a_time = $attendance['a_time'] ?? date('H:i:s');
            $a_datetime = $attendance['a_datetime'] ?? date('Y-m-d H:i:s');

            $stmt->execute([
                ':id_num' => $attendance['id_num'],
                ':is_log' => $attendance['is_log'],
                ':latitude' => $attendance['latitude'] ?? null,
                ':longitude' => $attendance['longitude'] ?? null,
                ':a_date' => $attendance['a_date'],
                ':a_time' => $a_time,
                ':a_datetime' => $a_datetime
            ]);

            $created[] = [
                'fa_reference' => $attendance['fa_reference'] ?? null,
                'hris_a_id' => $conn->lastInsertId(),
                'e_id' => $attendance['e_id'],
                'id_num' => $attendance['id_num'],
                'a_date' => $attendance['a_date'],
                'a_time' => $a_time
            ];
        }

        $conn->commit();

        echo json_encode([
            'status' => 'success',
            'message' => count($created) . ' records inserted',
            'created_records' => $created
        ]);

    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        error_log('Attendance Insert Error: ' . $e->getMessage());

        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to process attendance'
        ]);
    }
}


function get_all_employees_fa(PDO $conn, string $apiKey)
{
    header('Content-Type: application/json');

    try {
        $headers = getallheaders();

        if (!isset($headers['Authorization']) || $headers['Authorization'] !== "Bearer {$apiKey}") {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
            return;
        }

        $stmt = $conn->prepare(
            "SELECT 
                e.e_id,
                e.e_fname,
                e.e_mname,
                e.e_lname,
                e.id_num,
                f.file_attach,
                f.file_attach_orig
            FROM bs_employee e
            LEFT JOIN (
                SELECT e_id, file_attach, file_attach_orig,
                       ROW_NUMBER() OVER (PARTITION BY e_id ORDER BY f_id DESC) as rn
                FROM tbl_201_file
                WHERE file_name = 'ID Picture' AND is_deleted != '1'
            ) f ON e.e_id = f.e_id AND f.rn = 1
            WHERE e.is_deleted != '1'
            ORDER BY e.e_fname ASC"
        );

        $stmt->execute();
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = array_map(function ($e) {
            $image = $e['file_attach']
                ? '201file/attachment/' . $e['file_attach']
                : ($e['file_attach_orig']
                    ? '201file/attachment/' . $e['file_attach_orig']
                    : '201file/attachment/no-icon-id.png');

            return [
                'e_id' => $e['e_id'],
                'id_num' => $e['id_num'],
                'full_name' => trim("{$e['e_fname']} {$e['e_mname']} {$e['e_lname']}"),
                'image_link' => $image
            ];
        }, $employees);

        echo json_encode([
            'status' => 'success',
            'count' => count($result),
            'data' => $result
        ]);

    } catch (Exception $e) {
        error_log('Employee Fetch Error: ' . $e->getMessage());

        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to fetch employees'
        ]);
    }
}
