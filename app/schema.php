<?php
declare(strict_types=1);

/** Crea las tablas si no existen. Funciona en MySQL/MariaDB y SQLite. */
function ensure_schema(PDO $pdo): void
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $autoId = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $tables = [
        // Bitácora completa de lo que envía el backend.
        "CREATE TABLE IF NOT EXISTS events (
            id $autoId,
            delivery_id VARCHAR(64) NOT NULL UNIQUE,
            event VARCHAR(64) NOT NULL,
            payload TEXT NOT NULL,
            occurred_at INTEGER NOT NULL,
            received_at VARCHAR(19) NOT NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS users (
            user_id VARCHAR(36) PRIMARY KEY,
            role VARCHAR(20) NULL,
            full_name VARCHAR(100) NULL,
            major VARCHAR(100) NULL,
            is_driver INTEGER NOT NULL DEFAULT 0,
            registered_at VARCHAR(19) NULL,
            deleted_at VARCHAR(19) NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS rides (
            ride_id VARCHAR(36) PRIMARY KEY,
            driver_id VARCHAR(36) NULL,
            origin_name VARCHAR(200) NULL,
            destination_name VARCHAR(200) NULL,
            departure_time VARCHAR(40) NULL,
            available_seats INTEGER NULL,
            recurring VARCHAR(20) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ACTIVO',
            requests INTEGER NOT NULL DEFAULT 0,
            matches INTEGER NOT NULL DEFAULT 0,
            created_at VARCHAR(19) NULL,
            updated_at VARCHAR(19) NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS matches (
            match_id VARCHAR(36) PRIMARY KEY,
            ride_id VARCHAR(36) NULL,
            request_id VARCHAR(36) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ACTIVO',
            created_at VARCHAR(19) NULL,
            updated_at VARCHAR(19) NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS reports (
            report_id VARCHAR(36) PRIMARY KEY,
            match_id VARCHAR(36) NULL,
            category VARCHAR(50) NULL,
            description TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ABIERTO',
            created_at VARCHAR(19) NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS reviews (
            review_id VARCHAR(36) PRIMARY KEY,
            match_id VARCHAR(36) NULL,
            score INTEGER NULL,
            created_at VARCHAR(19) NULL
        )$engine",
    ];
    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }
}
