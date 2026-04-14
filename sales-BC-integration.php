<?php
/**
 * POS to Microsoft Business Central Integration Service
 * Description: Sincronización automatizada de ventas diarias. 
 * Resuelve el problema de redondeo de IVA (Penny-Rounding Issue) mediante 
 * un ajuste dinámico en la última línea del asiento contable.
 */

require_once 'config.php'; 

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

// Habilitamos el reporte de excepciones estricto para MySQLi (Buena práctica)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$html_report = "<h2>Log de Integración Business Central</h2>";

try {
    // --- 1. AUTENTICACIÓN OAUTH2 (Azure Active Directory) ---
    $urlToken = "https://login.microsoftonline.com/$tenantId/oauth2/v2.0/token";
    $postToken = [
        'grant_type'    => 'client_credentials',
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'scope'         => 'https://api.businesscentral.dynamics.com/.default'
    ];

    $ch = curl_init($urlToken);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postToken));
    $resToken = curl_exec($ch);
    $token = json_decode($resToken, true)['access_token'] ?? null;
    curl_close($ch);

    if (!$token) {
        throw new Exception("Falló la autenticación con Microsoft Graph/BC. Token no recibido.");
    }

    // --- 2. CONFIGURACIÓN DE ORIGEN Y DESTINO ---
    $conexion = new mysqli($host, $user, $pass, $db);

    // Mapeo de establecimientos a sus series de numeración en el ERP
    $stores_config = [
        "STORE_A" => ["serie" => "S-INV-01"],
        "STORE_B" => ["serie" => "S-INV-02"]
    ];

    foreach ($stores_config as $storeID => $cfg) {
        
        // --- CONSULTA PREPARADA (Evita Inyección SQL) ---
        $sql = "SELECT 
                'SALES_ACCOUNT_DEFAULT' as account, 
                COUNT(DISTINCT i.id) as ticket_count,
                ROUND(SUM(i.subtotal), 2) as base_total, 
                ROUND(SUM(i.tax), 2) as vat_total,
                ROUND(SUM(i.total), 2) as gross_total,
                p.cashier_name,
                m.cost_center_code,
                CONCAT(i.store_id, CAST(i.date_created AS DATE)) as ext_doc_no
                FROM pos_invoices i
                INNER JOIN pos_payments p ON p.invoice_id = i.id
                LEFT JOIN erp_mapping m ON m.pos_cashier_id = p.cashier_id
                WHERE DATE(i.date_created) = CURDATE() - INTERVAL 1 DAY
                AND i.store_id = ?
                GROUP BY p.cashier_id, m.cost_center_code;";
            
        $stmt = $conexion->prepare($sql);
        $stmt->bind_param("s", $storeID); // 's' indica que es un string
        $stmt->execute();
        $res = $stmt->get_result();
        $daily_summary = $res->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (empty($daily_summary)) {
            $html_report .= "<p>Store: $storeID - Sin ventas registradas hoy.</p>";
            continue;
        }

        // Totales de control del sistema origen (POS)
        $pos_base_sum  = round(array_sum(array_column($daily_summary, 'base_total')), 2); 
        $pos_vat_sum   = round(array_sum(array_column($daily_summary, 'vat_total')), 2);
        $pos_gross_sum = round(array_sum(array_column($daily_summary, 'gross_total')), 2);

        // --- 3. CONSTRUCCIÓN DEL PAYLOAD (JSON) ---
        $json_payload = [
            "externalDocumentNumber" => $daily_summary[0]['ext_doc_no'],
            "postingDate"            => date('Y-m-d'),
            "customerNumber"         => "GENERIC_CUST_BC",
            "postingNoSeries"        => $cfg['serie'],
            "salesInvoiceLines"      => []
        ];

        $accumulated_base = 0;
        $accumulated_vat  = 0;
        $total_lines = count($daily_summary);

        foreach ($daily_summary as $index => $row) {
            $is_last_line = ($index === $total_lines - 1);
            
            if ($is_last_line) {
                /** * PENNY ADJUSTMENT LOGIC:
                 * En la última línea, calculamos la base y el IVA por diferencia 
                 * entre el total esperado y lo ya acumulado. Esto garantiza que 
                 * la factura en el ERP cuadre al céntimo con el POS.
                 */
                $remaining_gross = $pos_gross_sum - ($accumulated_base + $accumulated_vat);
                $line_base = round($remaining_gross / 1.10, 2); // Asumiendo 10% IVA
                $line_vat  = round($remaining_gross - $line_base, 2);
            } else {
                $line_base = (float)$row['base_total'];
                $line_vat  = (float)$row['vat_total'];
            }

            $accumulated_base += $line_base;
            $accumulated_vat  += $line_vat;

            $json_payload["salesInvoiceLines"][] = [
                "lineType"         => "G/L Account",
                "lineObjectNumber" => $row['account'], 
                "description"      => "Ventas: " . $row['cashier_name'],
                "quantity"         => 1,
                "unitPrice"        => $line_base, 
                "taxCode"          => "IVA10", 
                "exactVatAmount"   => $line_vat,
                "dimensionCode"    => $row['cost_center_code']
            ];
        }

        // --- 4. ENVÍO A LA API CUSTOM DE BC ---
        $urlAPI = "https://api.businesscentral.dynamics.com/v2.0/$tenantId/$entorno/api/custom/v1.0/companies($companyId)/customInvoices";
        
        $ch2 = curl_init($urlAPI);
        curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch2, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode($json_payload));
        curl_setopt($ch2, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer $token",
            "Content-Type: application/json"
        ]);

        $response = curl_exec($ch2);
        $httpCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        curl_close($ch2); 

        // --- 5. AUDITORÍA POST-REGISTRO ---
        $html_report .= "<h4>Store: $storeID - Resultado HTTP: $httpCode</h4>";
    }

    $conexion->close();

} catch (Exception $e) {
    // Manejo de errores profesional en lugar de usar die()
    $errorMessage = "Error crítico durante la ejecución: " . $e->getMessage();
    
    // Guardamos el error en un log local del servidor
    error_log($errorMessage);
    
    // Añadimos el error al reporte HTML que se enviará por correo
    $html_report .= "<h3 style='color:red;'>⚠️ ALERTA DE FALLO</h3><p>{$errorMessage}</p>";
}

// --- 6. ENVÍO DE LOG POR EMAIL ---
// [Lógica de PHPMailer ya implementada en el original. Como la variable $html_report 
// siempre existe (incluso si falla y entra al catch), el correo llegará indicando el error exacto.]

echo "Proceso finalizado. Revisa el log de correo para más detalles.";