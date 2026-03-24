<?php
function get_employees(){
    include '../../global-library/database.php';
    include 'api_url.php';
  
    $apiKey = 'fa_trident'; // API key is securely stored on the server
    $externalApiUrl = $api_url;
    
    
    if (!checkInternet()) {
        echo json_encode(['error' => 'No internet connection']);
        exit;
    }

    try{
        $externalApiUrl .= "/api_service/index.php?action=fa_get_employees";
        
        // Read data from the client
        $clientData = json_decode(file_get_contents('php://input'), true);
    
        // Make the request to the external API
        $ch = curl_init($externalApiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($clientData));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        
        $response = curl_exec($ch);


        curl_close($ch);
        // Send the response back to the frontend

  
        $response_decode = json_decode($response, true);
        
        // Check if response has nested structure (like {"status":"success","data":[...]})
        if (is_array($response_decode) && isset($response_decode['data'])) {
            $employees_array = $response_decode['data'];
        } else {
            $employees_array = $response_decode;
        }
        
        // Validate response format
        if (!$employees_array || !is_array($employees_array)) {
            echo json_encode([
                'status' => 'error',
                'message' => 'Invalid response from HRIS API',
                'debug' => [
                    'raw_response' => substr($response, 0, 200),
                    'json_error' => json_last_error_msg()
                ]
            ]);
            return;
        }
       
        $existing_employees = $conn->prepare("SELECT e_id, id_num FROM bs_employee ");
        $existing_employees->execute();
        $existing_employees = $existing_employees->fetchAll();

        $new_employees = 0;
        $updated_employees = 0;
        
        foreach ($employees_array as $employee){
            // Validate employee structure
            if (!is_array($employee) || !isset($employee['e_id'])) {
                continue;
            }
            
            $e_id = $employee['e_id'];

            $employee_exists = array_filter($existing_employees, function($emp) use ($e_id){
                return $emp['e_id'] == $e_id;
            });

            if (empty($employee_exists)){
                $stmt = $conn->prepare("INSERT INTO bs_employee SET e_id = :e_id, id_num = :id_num, firstname = :e_fname, middlename = :e_mname, lastname = :e_lname, is_registered = '0', image = :image, is_deleted = '0'");
                $stmt->bindParam(':e_id', $employee['e_id']);
                $stmt->bindParam(':id_num', $employee['id_num']);
                $stmt->bindParam(':e_fname', $employee['e_fname']);
                $stmt->bindParam(':e_mname', $employee['e_mname']);
                $stmt->bindParam(':e_lname', $employee['e_lname']);
                $stmt->bindParam(':image', $employee['image_link']);
                $stmt->execute();
                $new_employees++;
            }

            if(!empty($employee_exists)){
                $stmt = $conn->prepare("UPDATE bs_employee SET id_num = :id_num WHERE e_id = :e_id");
                $stmt->bindParam(':id_num', $employee['id_num']);
                $stmt->bindParam(':e_id', $employee['e_id']);
                $stmt->execute();
                $updated_employees++;
            }
        }

        echo json_encode([
            'status' => 'success',
            'message' => 'Employee sync completed',
            'employees_synced' => count($employees_array),
            'new_employees' => $new_employees,
            'updated_employees' => $updated_employees,
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    
    } catch (Exception $e) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Employee sync failed: ' . $e->getMessage(),
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }
}
