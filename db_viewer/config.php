<?php
// ============================================================
//  CONFIGURATION DE LA BASE DE DONNÉES
//  Modifier ces valeurs selon votre environnement
// ============================================================

define('DB_HOST',     'localhost');
define('DB_PORT',     3306);
define('DB_NAME',     'ma_base');
define('DB_USER',     'root');
define('DB_PASS',     '');
define('DB_CHARSET',  'utf8mb4');

// Nombre de lignes par page par défaut
define('DEFAULT_PAGE_SIZE', 50);

// Taille max de page autorisée (sécurité)
define('MAX_PAGE_SIZE', 500);

// Tables à exclure de l'affichage (optionnel)
define('EXCLUDED_TABLES', []);

// Mode lecture seule : mettre à true pour désactiver toute modification
define('READ_ONLY', false);
