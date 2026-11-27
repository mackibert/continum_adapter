<?php
// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/connect_ohne_nav.php';
//include $project_root . 'helper/dbNav.php';
$debug = 0;

//------------------------------------------
// Pfad-Include für verschiedene Umgebungen

// Datenbankverbindungen prüfen
if (!isset($dbAdapter)) {
    die("Fehler: Datenbankverbindungen nicht verfügbar. Prüfen Sie connect.php!");
}

// Konfiguration
$baorder_table = "baorder";
$baorder_source = "aktionspartner_bestellung";
$bamaterial_table = "bamaterial";
$bamaterial_source = "aktionspartner_aktionsmaterial";
$keyfield = "ID";

// Logging-Konfiguration
$log_data = array(
    'start_time' => microtime(true),
    'steps' => array(),
    'errors' => array(),
    'summary' => array()
);

/**
 * Startet einen neuen Logging-Schritt
 */
function logStep($step_name, $description = '') {
    global $log_data;
    $log_data['steps'][] = array(
        'name' => $step_name,
        'description' => $description,
        'start_time' => microtime(true),
        'end_time' => null,
        'duration' => null,
        'records_processed' => 0,
        'status' => 'running'
    );
    return count($log_data['steps']) - 1;
}

/**
 * Beendet einen Logging-Schritt
 */
function logStepEnd($step_index, $records_processed = 0, $status = 'completed') {
    global $log_data;
    $end_time = microtime(true);
    $log_data['steps'][$step_index]['end_time'] = $end_time;
    $log_data['steps'][$step_index]['duration'] = $end_time - $log_data['steps'][$step_index]['start_time'];
    $log_data['steps'][$step_index]['records_processed'] = $records_processed;
    $log_data['steps'][$step_index]['status'] = $status;
}

/**
 * Protokolliert einen Fehler
 */
function logError($message, $step = '') {
    global $log_data;
    $log_data['errors'][] = array(
        'time' => date('Y-m-d H:i:s'),
        'step' => $step,
        'message' => $message
    );
}

/**
 * Formatiert Zeitdauer in lesbares Format
 */
function formatDuration($seconds) {
    if ($seconds < 1) {
        return round($seconds * 1000, 2) . ' ms';
    } else if ($seconds < 60) {
        return round($seconds, 3) . ' s';
    } else {
        return round($seconds / 60, 2) . ' min';
    }
}

/**
 * Führt Batch-Insert mit REPLACE INTO aus (schützt vor reservierten Spaltennamen)
 */
function executeBatchInsert($db, $table, $columns, $values, $update_parts = array()) {
    // Alle Spaltennamen in Backticks setzen (schützt vor reservierten Wörtern)
    $escaped_columns = array();
    foreach ($columns as $col) {
        $escaped_columns[] = "`" . $col . "`";
    }
    $column_list = implode(", ", $escaped_columns);
    $values_list = implode(", ", $values);
    $update_clause = implode(", ", $update_parts);
    
    $column_list = str_replace('`update`', '`ts`', $column_list); // Beispiel für reserviertes Wort
    // REPLACE INTO verwenden um Probleme mit reservierten Spaltennamen zu vermeiden
    $sql = "REPLACE INTO `$table` ($column_list) VALUES $values_list";
    $result = mysqli_query($db, $sql);
    
    if (!$result) {
        $error_msg = "Batch-Insert Fehler in Tabelle {$table}: " . mysqli_error($db);
        logError($error_msg, 'Batch-Insert');
        // Debug: SQL ausgeben bei Fehler
        logError("SQL: " . $sql, 'Batch-Insert');
        throw new Exception($error_msg);
    }
    
    return $result;
}

/**
 * Generiert Markdown-Report für BA-Bestellungen Sync
 */
function generateMarkdownReport() {
    global $log_data;
    
    $total_duration = microtime(true) - $log_data['start_time'];
    $total_records = array_sum(array_column($log_data['steps'], 'records_processed'));
    $success_steps = count(array_filter($log_data['steps'], function($step) { return $step['status'] === 'completed'; }));
    $error_count = count($log_data['errors']);
    
    $markdown = "# BA Bestellungen Synchronisation Report\n\n";
    $markdown .= "**Ausführungsdatum:** " . date('d.m.Y H:i:s') . "\n";
    $markdown .= "**Gesamtdauer:** " . formatDuration($total_duration) . "\n";
    $markdown .= "**Verarbeitete Datensätze:** " . number_format($total_records) . "\n";
    $markdown .= "**Erfolgreiche Schritte:** {$success_steps}/" . count($log_data['steps']) . "\n";
    $markdown .= "**Fehler:** {$error_count}\n\n";
    
    // Performance-Übersicht
    $markdown .= "## 📊 Performance-Übersicht\n\n";
    if ($total_records > 0) {
        $records_per_second = round($total_records / $total_duration, 2);
        $markdown .= "- **Durchsatz:** {$records_per_second} Datensätze/Sekunde\n";
    }
    
    $markdown .= "- **Durchschnittliche Schrittdauer:** " . formatDuration($total_duration / count($log_data['steps'])) . "\n\n";
    
    // Synchronisations-Übersicht
    $markdown .= "## 🔄 Synchronisierte Tabellen\n\n";
    $markdown .= "- **baorder**: Aktionspartner-Bestellungen\n";
    $markdown .= "- **bamaterial**: Aktionsmaterial-Bestellungen\n\n";
    
    // Detaillierte Schritte
    $markdown .= "## 🔄 Ausführungsschritte\n\n";
    foreach ($log_data['steps'] as $i => $step) {
        $status_icon = $step['status'] === 'completed' ? '✅' : ($step['status'] === 'error' ? '❌' : '🔄');
        $markdown .= "### {$status_icon} Schritt " . ($i + 1) . ": {$step['name']}\n\n";
        
        if (!empty($step['description'])) {
            $markdown .= "**Beschreibung:** {$step['description']}\n\n";
        }
        
        $markdown .= "- **Status:** " . ucfirst($step['status']) . "\n";
        $markdown .= "- **Startzeit:** " . date('H:i:s', $step['start_time']) . "\n";
        
        if ($step['end_time']) {
            $markdown .= "- **Endzeit:** " . date('H:i:s', $step['end_time']) . "\n";
            $markdown .= "- **Dauer:** " . formatDuration($step['duration']) . "\n";
        }
        
        $markdown .= "- **Verarbeitete Datensätze:** " . number_format($step['records_processed']) . "\n";
        
        if ($step['records_processed'] > 0 && $step['duration'] > 0) {
            $rate = round($step['records_processed'] / $step['duration'], 2);
            $markdown .= "- **Verarbeitungsrate:** {$rate} Datensätze/Sekunde\n";
        }
        
        $markdown .= "\n";
    }
    
    // Fehler-Log
    if (!empty($log_data['errors'])) {
        $markdown .= "## ❌ Fehler-Protokoll\n\n";
        foreach ($log_data['errors'] as $error) {
            $markdown .= "- **{$error['time']}** [{$error['step']}]: {$error['message']}\n";
        }
        $markdown .= "\n";
    }
    
    // Statistiken
    $markdown .= "## 📈 Detailstatistiken\n\n";
    $markdown .= "| Schritt | Datensätze | Dauer | Rate (DS/s) | Status |\n";
    $markdown .= "|---------|------------|-------|-------------|--------|\n";
    
    foreach ($log_data['steps'] as $step) {
        $rate = ($step['records_processed'] > 0 && $step['duration'] > 0) 
            ? round($step['records_processed'] / $step['duration'], 2) 
            : '-';
        $duration = $step['duration'] ? formatDuration($step['duration']) : '-';
        $status_icon = $step['status'] === 'completed' ? '✅' : ($step['status'] === 'error' ? '❌' : '🔄');
        
        $markdown .= "| {$step['name']} | " . number_format($step['records_processed']) . " | {$duration} | {$rate} | {$status_icon} |\n";
    }
    
    $markdown .= "\n---\n";
    $markdown .= "*Report generiert am " . date('d.m.Y H:i:s') . "*\n";
    
    return $markdown;
}

/**
 * Synchronisiert Bestellungen von Nav zu Adapter (optimiert mit Batch-Insert)
 */
function syncBaorder($dbNav, $dbAdapter, $table, $source_table, $keyfield) {
    $step_index = logStep('Bestellungen-Synchronisation', 'Kopiert Aktionspartner-Bestellungen von Nav zu Adapter (baorder)');
    
    try {
        // Tabelle leeren
        mysqli_query($dbAdapter, "TRUNCATE TABLE `" . $table . "`");
        
        // Anzahl Datensätze ermitteln
        $count_result = mysqli_query($dbNav, "SELECT COUNT(*) as count FROM `" . $source_table . "`");
        $count_row = mysqli_fetch_assoc($count_result);
        $total_records = $count_row['count'];
        if ($count_result instanceof mysqli_result) { mysqli_free_result($count_result); }
        
        // Daten STREAMEN (unbuffered) statt die ganze Quelltabelle in den RAM zu puffern
        $re = mysqli_query($dbNav, "SELECT * FROM `" . $source_table . "`", MYSQLI_USE_RESULT);
        
        if (!$re) {
            logError("Konnte Daten aus {$source_table} nicht laden", 'Bestellungen-Sync');
            logStepEnd($step_index, 0, 'error');
            return;
        }
        
        $batch_size = 500;
        $batch_values = array();
        $columns = null;
        $update_parts = array();
        
        while ($i = mysqli_fetch_assoc($re)) {
            // Spalten und Update-Klausel nur einmal bestimmen
            if ($columns === null) {
                $columns = array_keys($i);
                foreach ($columns as $col) {
                    if ($col !== $keyfield) {
                        $update_parts[] = "`$col` = VALUES(`$col`)";
                    }
                }
            }
            
            // Werte escapen und sammeln
            $escaped_values = array();
            foreach ($i as $value) {
                $escaped_values[] = "'" . mysqli_real_escape_string($dbAdapter, $value) . "'";
            }
            
            $batch_values[] = "(" . implode(", ", $escaped_values) . ")";
            
            // Batch ausführen wenn Grenze erreicht
            if (count($batch_values) >= $batch_size) {
                executeBatchInsert($dbAdapter, $table, $columns, $batch_values, $update_parts);
                $batch_values = array();
            }
        }
        
        // Restliche Daten einfügen
        if (count($batch_values) > 0) {
            executeBatchInsert($dbAdapter, $table, $columns, $batch_values, $update_parts);
        }
        
        if ($re instanceof mysqli_result) { mysqli_free_result($re); }
        
        logStepEnd($step_index, $total_records, 'completed');
        
    } catch (Exception $e) {
        if (isset($re) && $re instanceof mysqli_result) { mysqli_free_result($re); }
        logError("Fehler bei Bestellungen-Sync: " . $e->getMessage(), 'Bestellungen-Sync');
        logStepEnd($step_index, 0, 'error');
        throw $e;
    }
}

/**
 * Synchronisiert Aktionsmaterial von Nav zu Adapter (optimiert mit Batch-Insert)
 */
function syncBamaterial($dbNav, $dbAdapter, $table, $source_table, $keyfield) {
    $step_index = logStep('Material-Synchronisation', 'Kopiert Aktionsmaterial-Daten von Nav zu Adapter (bamaterial)');
    
    try {
        // Tabelle leeren
        mysqli_query($dbAdapter, "TRUNCATE TABLE `" . $table . "`");
        
        // Anzahl Datensätze ermitteln
        $count_result = mysqli_query($dbNav, "SELECT COUNT(*) as count FROM `" . $source_table . "`");
        $count_row = mysqli_fetch_assoc($count_result);
        $total_records = $count_row['count'];
        if ($count_result instanceof mysqli_result) { mysqli_free_result($count_result); }
        
        // Daten STREAMEN (unbuffered) statt die ganze Quelltabelle in den RAM zu puffern
        $re = mysqli_query($dbNav, "SELECT * FROM `" . $source_table . "`", MYSQLI_USE_RESULT);
        
        if (!$re) {
            logError("Konnte Daten aus {$source_table} nicht laden", 'Material-Sync');
            logStepEnd($step_index, 0, 'error');
            return;
        }
        
        $batch_size = 500;
        $batch_values = array();
        $columns = null;
        $update_parts = array();
        
        while ($i = mysqli_fetch_assoc($re)) {
            // Spalten und Update-Klausel nur einmal bestimmen
            if ($columns === null) {
                $columns = array_keys($i);
                foreach ($columns as $col) {
                    if ($col !== $keyfield) {
                        $update_parts[] = "`$col` = VALUES(`$col`)";
                    }
                }
            }
            
            // Werte escapen und sammeln
            $escaped_values = array();
            foreach ($i as $value) {
                $escaped_values[] = "'" . mysqli_real_escape_string($dbAdapter, $value) . "'";
            }
            
            $batch_values[] = "(" . implode(", ", $escaped_values) . ")";
            
            // Batch ausführen wenn Grenze erreicht
            if (count($batch_values) >= $batch_size) {
                executeBatchInsert($dbAdapter, $table, $columns, $batch_values, $update_parts);
                $batch_values = array();
            }
        }
        
        // Restliche Daten einfügen
        if (count($batch_values) > 0) {
            executeBatchInsert($dbAdapter, $table, $columns, $batch_values, $update_parts);
        }
        
        if ($re instanceof mysqli_result) { mysqli_free_result($re); }
        
        logStepEnd($step_index, $total_records, 'completed');
        
    } catch (Exception $e) {
        if (isset($re) && $re instanceof mysqli_result) { mysqli_free_result($re); }
        logError("Fehler bei Material-Sync: " . $e->getMessage(), 'Material-Sync');
        logStepEnd($step_index, 0, 'error');
        throw $e;
    }
}

// Hauptausführung - BA Bestellungen Synchronisation
$main_step = logStep('Gesamtsynchronisation', 'Vollständige BA-Bestellungen-Synchronisation mit Transaktionsunterstützung');

try {
    // Transaktionsbasierte Synchronisation für Datenkonsistenz
    mysqli_autocommit($dbAdapter, false);
    
    // 1. Bestellungen synchronisieren (baorder)
    //syncBaorder($dbNav, $dbAdapter, $baorder_table, $baorder_source, $keyfield);
    
    // 2. Material synchronisieren (bamaterial)  
    //syncBamaterial($dbNav, $dbAdapter, $bamaterial_table, $bamaterial_source, $keyfield);
    
    // Transaktion bestätigen
    mysqli_commit($dbAdapter);
    
    $total_records = array_sum(array_column($log_data['steps'], 'records_processed'));
    logStepEnd($main_step, $total_records, 'completed');
    
} catch (Exception $e) {
    // Bei Fehler: Rollback
    mysqli_rollback($dbAdapter);
    logError("Kritischer Fehler bei Hauptausführung: " . $e->getMessage(), 'Hauptausführung');
    logStepEnd($main_step, 0, 'error');
    
    // Report auch bei Fehler generieren
    $report_content = generateMarkdownReport();
    file_put_contents('ba_bestellungen_error_report_' . date('Y-m-d_H-i-s') . '.md', $report_content);
    
    throw $e;
} finally {
    // Autocommit wieder aktivieren
    mysqli_autocommit($dbAdapter, true);
}

// Erfolgreichen Report generieren und speichern
$report_step = logStep('Report-Generierung', 'Erstellt detaillierten Markdown-Report der BA-Bestellungen-Synchronisation');
try {
    $report_content = generateMarkdownReport();
    $report_filename = '_archives/ba_archive/ba_bestellungen_report_' . date('Y-m-d_H-i-s') . '.md';
    
    if (file_put_contents($report_filename, $report_content)) {
        logStepEnd($report_step, 1, 'completed');
        echo "✅ BA-Bestellungen-Synchronisation erfolgreich abgeschlossen!\n";
        echo "📄 Detaillierter Report gespeichert: {$report_filename}\n";
        $sql_admin = ("insert into logbook (job, message, full, color) values ('ba_orders', '✅ BA-Orders Synchronisation (md)', '" . $report_content . "', 'green')");
        mysqli_query($dbAdapter, $sql_admin);
        //mysqli_close($dbAdapter);

    } else {
        logError("Konnte Report nicht speichern", 'Report-Generierung');
        logStepEnd($report_step, 0, 'error');
        echo "⚠️ Synchronisation abgeschlossen, aber Report konnte nicht gespeichert werden.\n";
        $sql_admin = ("insert into logbook (job, message, full, color) values ('ba_orders', '⚠️ BA-Orders Synchronisation (md)', '" . $report_content . "', 'red')");
        mysqli_query($dbAdapter, $sql_admin);
    }
    
} catch (Exception $e) {
    logError("Fehler bei Report-Generierung: " . $e->getMessage(), 'Report-Generierung');
    logStepEnd($report_step, 0, 'error');
    echo "⚠️ Synchronisation abgeschlossen, aber Report-Generierung fehlgeschlagen.\n";
}

// Datenbankverbindungen schließen
//mysqli_close($dbNav);
mysqli_close($dbAdapter);

?>
