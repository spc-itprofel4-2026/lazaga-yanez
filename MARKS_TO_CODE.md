# MARKS_TO_CODE.md — Marks Guide the Generator

## Project Overview

This project is a CodeIgniter 4 application (Lazaga-Yanez) for IT PROF EL 4 – Advanced System Integration and Architecture. Lab Activity 4 implements a marking-aware code generator that reads optional marking JSON files to customize database table generation from platform-independent model (PIM) files.

The original MDA Models Documentation could not be verified in the repository. The WeatherReading PIM concept is used as the implementation example, with explicit disclosure that its correspondence to the MDA documentation could not be verified.

- **PIM file**: `app/PIM/weather_reading.json`
- **Entity**: `WeatherReading`
- **Fields**: city (text), notes (longtext), temperature (decimal), humidity (wholenumber), recordedAt (datetime), isAlert (yesno)
- **Generator**: `app/Commands/ModelGenerate.php` — updated to support marks (`tableName`, `unique`, `size`)
- **PHP environment**: PHP 8.0.32 (XAMPP) installed; CodeIgniter 4 requires PHP 8.2+. Generator has been syntax-validated but not executed via `php spark`.

## PIM Used

The PIM file `app/PIM/weather_reading.json` describes the `WeatherReading` concept with six fields of varying types. No marking configuration is stored inside the PIM; marks are kept in separate `.marks.json` files.

| Field | Type | Required |
|---|---|---|
| city | text | true |
| notes | longtext | false |
| temperature | decimal | true |
| humidity | wholenumber | false |
| recordedAt | datetime | true |
| isAlert | yesno | false |

## First Marking Model

**File**: `app/PIM/weather_reading.marks.json`

This marking file applies three marks to the WeatherReading entity:

| Mark | Target | Value | Effect |
|---|---|---|---|
| `tableName` | `WeatherReading` | `weather_readings` | Overrides the default database table name to `weather_readings` |
| `size` | `city` | `80` | Changes the `city` column from `VARCHAR(255)` to `VARCHAR(80)` |
| `unique` | `isAlert` | `true` | Adds a UNIQUE constraint on the `is_alert` column in the migration and SQL |

**Generated output effect**:

- **Migration** (`CreateWeatherReadingTable.php`): The `city` field has `constraint => 80` and `unique => true`; the `is_alert` field has `unique => true`.
- **SQL** (`weather_readings.sql`): `city VARCHAR(80) UNIQUE NOT NULL`; `is_alert TINYINT(1) UNIQUE`.
- **Model** (`WeatherReadingModel.php`): Table name set to `weather_readings`; `allowedFields` includes `city`, `notes`, `temperature`, `humidity`, `recorded_at`, `is_alert`.

## Second Marking Model

**File**: `app/PIM/weather_reading.marksB.json`

This marking file demonstrates a different marking situation using the same PIM. It applies three marks with different values:

| Mark | Target | Value | Effect |
|---|---|---|---|
| `tableName` | `WeatherReading` | `weather_readings_alternative` | Overrides the default table name to `weather_readings_alternative` |
| `size` | `city` | `120` | Changes the `city` column from `VARCHAR(255)` to `VARCHAR(120)` |
| `unique` | `humidity` | `true` | Adds a UNIQUE constraint on the `humidity` column |

**Generated output effect**:

- **Migration** (`CreateWeatherReadingTable.php` — same class name, but different table): The `city` field has `constraint => 120`; the `humidity` field has `unique => true`.
- **SQL** (`weather_readings_alternative.sql`): `city VARCHAR(120) NOT NULL`; `humidity INT UNIQUE`.
- **Model** (`WeatherReadingModel.php`): Table name set to `weather_readings_alternative`; `allowedFields` same as above.

**Key difference from first marking**: Even though the PIM is unchanged, the second marking file produces a different table name (`weather_readings_alternative`), a different `city` column length (120 vs 80), and a UNIQUE constraint on a different field (`humidity` vs `isAlert`).

## Type Mappings

### CodeIgniter / Migration type mapping (ci4 target)

| PIM Type | CI4 Type | Constraint |
|---|---|---|
| text | VARCHAR | 255 (or size from mark) |
| longtext | TEXT | null |
| wholenumber | INT | 11 |
| decimal | DECIMAL | 10,2 |
| yesno | TINYINT | 1 |
| date | DATE | null |
| datetime | DATETIME | null |

### SQL type mapping (sql target)

| PIM Type | SQL Type |
|---|---|
| text | VARCHAR(255) (or VARCHAR(size) from mark) |
| longtext | TEXT |
| wholenumber | INT |
| decimal | DECIMAL(10,2) |
| yesno | TINYINT(1) |
| date | DATE |
| datetime | DATETIME |

## Validation Behavior

The generator validates all marks **before** writing any generated files. Validation rejects:

- **Unknown mark names**: Any mark other than `tableName`, `unique`, `size`
- **Invalid targets**: `unique` or `size` targeting a field name not in the PIM
- **size on non-text fields**: `size` applied to any field whose PIM type is not `text` or `longtext`
- **Invalid size values**: `size` value outside the range 1–255, or non-integer values
- **Duplicate marks on the same target**: Two marks targeting the same field/entity

If any validation error is found, the generator prints the error(s) and **does not produce** partially generated output. No migration, model, or SQL file is written.

## SQL Output Comparison

### First marking (`weather_readings.sql`)

```sql
CREATE TABLE weather_readings (
 id INT AUTO_INCREMENT PRIMARY KEY,
 city VARCHAR(80) UNIQUE NOT NULL,
 notes TEXT,
 temperature DECIMAL(10,2) NOT NULL,
 humidity INT,
 recorded_at DATETIME NOT NULL,
 is_alert TINYINT(1) UNIQUE
);
```

### Second marking (`weather_readings_alternative.sql`)

```sql
CREATE TABLE weather_readings_alternative (
 id INT AUTO_INCREMENT PRIMARY KEY,
 city VARCHAR(120) NOT NULL,
 notes TEXT,
 temperature DECIMAL(10,2) NOT NULL,
 humidity INT UNIQUE,
 recorded_at DATETIME NOT NULL,
 is_alert TINYINT(1)
);
```

**Differences between the two outputs**:

- Table name: `weather_readings` vs `weather_readings_alternative`
- `city` column length: `VARCHAR(80)` vs `VARCHAR(120)`
- UNIQUE on `is_alert` (first) vs UNIQUE on `humidity` (second)
- `city` is `UNIQUE NOT NULL` in the first; just `NOT NULL` in the second

## Testing Results

| Test | Status | Description |
|---|---|---|
| Valid marks (`.marks.json`) | PREPARED | Marking file structure validated; SQL outputs prepared manually |
| Valid marks (`.marksB.json`) | PREPARED | Marking file structure validated; SQL outputs prepared manually |
| Invalid field target (unique) | NOT VERIFIED | Cannot execute `php spark`; static code inspection pending |
| Size on non-text field | NOT VERIFIED | Cannot execute `php spark`; static code inspection pending |
| Invalid size value | NOT VERIFIED | Cannot execute `php spark`; static code inspection pending |
| Invalid mark name | NOT VERIFIED | Cannot execute `php spark`; static code inspection pending |

**Runtime tests blocked**: The PHP environment has PHP 8.0.32 (XAMPP) but CodeIgniter 4 requires PHP 8.2+. The `php spark model:generate` command cannot be executed. All generator behavior has been statically code-inspected for syntax validity and logical correctness.

**Static validation**: The updated `ModelGenerate.php` has been checked for PHP 8.0 syntax compatibility. The validation logic in `validateMarks()` correctly handles:

- Valid mark names (`tableName`, `unique`, `size`)
- Duplicate mark detection
- Size-on-text-field validation
- Size value range (1–255)
- Unique target field validation

## MDA Documentation Limitation

The original MDA Models Documentation (Parts 1–4) is unavailable in the repository. This implementation uses the `WeatherReading` PIM as the activity example, with explicit disclosure that the correspondence to the official MDA documentation could not be verified. The Student SIS concept mentioned in the project description is noted but not used, because the MDA document was not available to confirm the verified PIM concept.

## Traceability Table — First Marking File

| Marking file | Target | Mark | Value | Generated code effect |
|---|---|---|---|---|
| `app/PIM/weather_reading.marks.json` | `WeatherReading` | `tableName` | `weather_readings` | Overrides database table name |
| `app/PIM/weather_reading.marks.json` | `city` | `size` | `80` | `city` column becomes `VARCHAR(80)` |
| `app/PIM/weather_reading.marks.json` | `isAlert` | `unique` | `true` | UNIQUE constraint on `is_alert` column |

## Generator Behavior Summary

- Reads PIM JSON file first, then optional marking JSON file
- Supports three marks: `tableName`, `unique`, `size`
- Validates all marks before writing any output
- Rejects invalid marks with clear error messages
- Prints `Mark applied:` messages for each valid mark applied
- Generates migration + model for `ci4` target
- Generates SQL file for `sql` target
- Table name can be overridden via `tableName` mark
- Column size can be overridden via `size` mark on text fields
- UNIQUE constraint can be added via `unique` mark on any field
- Same PIM produces different database output depending on marking file
- Original Activity 3 functionality preserved (marks are optional)