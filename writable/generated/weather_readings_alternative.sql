CREATE TABLE weather_readings_alternative (
 id INT AUTO_INCREMENT PRIMARY KEY,
 city VARCHAR(120) NOT NULL,
 notes TEXT,
 temperature DECIMAL(10,2) NOT NULL,
 humidity INT UNIQUE,
 recorded_at DATETIME NOT NULL,
 is_alert TINYINT(1)
);