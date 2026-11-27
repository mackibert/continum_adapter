<?php
declare(strict_types=1);

function ordersNavigation(string $active): void
{
    if (in_array($active,['manuelle_bestellung','manuelle_bestellung_admin'],true)) return;
    $checks=['shopping_abgleich','shopping_verbindungen'];
    $transfer=['orderstatus','ordersync','order_metrics'];
    $section=in_array($active,['shopping_z2x','bestellnummern_abgleich'],true)?'numbers':($active==='bestell_mails'?'mail':(in_array($active,$checks,true)?'check':(in_array($active,$transfer,true)?'transfer':'list')));
    $tabs=[['list','bestellungen.php','Übersicht'],['numbers','bestellnummern_abgleich.php','Bestellnummern-Abgleich'],['check','shopping_abgleich.php','Prüfung & Reparatur'],['transfer','orderstatus.php','BC-Übertragung'],['mail','bestell_mails.php','Bestell-E-Mails']];
    echo '<nav class="nav nav-tabs mb-3" aria-label="Bestellbereiche">';
    foreach ($tabs as [$key,$href,$label]) echo '<a class="nav-link'.($section===$key?' active':'').'"'.($section===$key?' aria-current="page"':'').' href="'.$href.'">'.e($label).'</a>';
    echo '</nav>';
    $sub=[];
    if ($section==='check') $sub=[['shopping_abgleich','shopping_abgleich.php','Abgleich und Reparatur'],['shopping_verbindungen','shopping_verbindungen.php','Grafische Verbindungen']];
    if ($section==='transfer') {
        $sub=[['orderstatus','orderstatus.php','Status und Verlauf']];
        if (isAdmin()) $sub=array_merge($sub,[['ordersync','ordersync.php','Übertragung starten'],['order_metrics','order_metrics.php','Laufzeiten']]);
    }
    if ($sub) {
        echo '<nav class="nav nav-pills gap-2 mb-3" aria-label="Ansichten">';
        foreach ($sub as [$key,$href,$label]) echo '<a class="nav-link py-1'.($active===$key?' active':'').'"'.($active===$key?' aria-current="page"':'').' href="'.$href.'">'.e($label).'</a>';
        echo '</nav>';
    }
}
