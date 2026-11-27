<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/address_streets_data.php';

function addrMirrorEnsureSchema(PDO $db): void
{
    if ($db->inTransaction()) throw new RuntimeException('Spiegel-Schema muss vor der Transaktion vorbereitet werden.');
    addrStreetsEnsureSchema($db);
    foreach (['address_database_records','address_database_staging','address_database_sync',
        'address_postal_codes','address_streets','address_streets_mirror_state'] as $table) {
        $s=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $s->execute([$table]);
        if (strcasecmp((string)$s->fetchColumn(),'InnoDB')!==0) throw new RuntimeException('Adress-Spiegelung benötigt InnoDB: '.$table);
    }
    $db->exec('DROP TEMPORARY TABLE IF EXISTS addr_mirror_postal');
    $db->exec('DROP TEMPORARY TABLE IF EXISTS addr_mirror_streets');
    $db->exec('CREATE TEMPORARY TABLE addr_mirror_postal LIKE address_postal_codes');
    $db->exec('CREATE TEMPORARY TABLE addr_mirror_streets LIKE address_streets');
}

/** Caller holds the address-database lock and owns the publication transaction. */
function addrMirrorPublish(PDO $db): array
{
    if (!$db->inTransaction()) throw new RuntimeException('Adress-Spiegelung benötigt eine gemeinsame Transaktion.');
    // SQL-side projection avoids a PHP full-table scan and millions of individual upserts.
    $source="(SELECT
        TRIM(REGEXP_REPLACE(postal_code, '[[:space:]]+', ' ')) postal_code,
        TRIM(REGEXP_REPLACE(city, '[[:space:]]+', ' ')) city,
        TRIM(REGEXP_REPLACE(street, '[[:space:]]+', ' ')) street,
        UPPER(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(raw_json,'$.countryCode')),''),'DE')) country_code
        FROM address_database_records) src";
    $postalValid="country_code='DE' AND postal_code REGEXP '^[0-9]{5}$' AND city<>'' AND city<>'-' AND CHAR_LENGTH(city)<=120";
    $streetValid=$postalValid." AND street<>'' AND street<>'-' AND CHAR_LENGTH(street)<=160";
    $stats=$db->query("SELECT COUNT(*) source_rows,
        COALESCE(SUM(NOT ($postalValid)),0) skipped_postal_rows,
        COALESCE(SUM(NOT ($streetValid)),0) skipped_street_rows FROM $source")->fetch(PDO::FETCH_ASSOC);
    $stats=array_map('intval',$stats);
    if ($stats['source_rows']>0 && $stats['skipped_postal_rows']===$stats['source_rows']) {
        throw new RuntimeException('Keine gültigen PLZ-/Ortsdaten in der Adressdatenbank; Zielbestand wird nicht geleert.');
    }
    $db->exec("INSERT INTO addr_mirror_postal(country_code,postal_code,city)
        SELECT 'DE',postal_code,MIN(city) FROM $source WHERE $postalValid GROUP BY postal_code,city");
    $db->exec("INSERT INTO addr_mirror_streets(country_code,postal_code,city,street)
        SELECT 'DE',postal_code,MIN(city),MIN(street) FROM $source WHERE $streetValid GROUP BY postal_code,city,street");
    foreach (['postal'=>'address_postal_codes','streets'=>'address_streets'] as $kind=>$target) {
        $stage='addr_mirror_'.$kind;
        $columns=$kind==='postal'?'country_code,postal_code,city':'country_code,postal_code,city,street';
        $join='s.country_code=t.country_code AND s.postal_code=t.postal_code AND s.city=t.city'
            .($kind==='streets'?' AND s.street=t.street':'');
        $stats[$kind.'_before']=(int)$db->query("SELECT COUNT(*) FROM $target")->fetchColumn();
        $stats[$kind.'_deleted']=$db->exec("DELETE t FROM $target t LEFT JOIN $stage s ON $join WHERE s.id IS NULL");
        $update=$kind==='postal'?'city=VALUES(city),district=NULL,federal_state=NULL':'city=VALUES(city),street=VALUES(street)';
        $db->exec("INSERT INTO $target($columns) SELECT $columns FROM $stage WHERE 1=1 ON DUPLICATE KEY UPDATE $update");
        $stats[$kind.'_after']=(int)$db->query("SELECT COUNT(*) FROM $target")->fetchColumn();
        $expected=(int)$db->query("SELECT COUNT(*) FROM $stage")->fetchColumn();
        if ($expected!==$stats[$kind.'_after']) throw new RuntimeException('Adress-Spiegelung: Zielanzahl stimmt nicht mit der Quelle überein.');
    }
    $s=$db->prepare("INSERT INTO address_streets_mirror_state(id,completed_at,stats_json) VALUES(1,UTC_TIMESTAMP(),?)
        ON DUPLICATE KEY UPDATE completed_at=VALUES(completed_at),stats_json=VALUES(stats_json)");
    $s->execute([json_encode($stats,JSON_THROW_ON_ERROR)]);
    return $stats;
}
