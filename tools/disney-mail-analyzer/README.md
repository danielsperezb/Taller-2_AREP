# Disney Mail Analyzer (diagnóstico aislado)

Herramienta de diagnóstico para analizar correos Disney/MyDisney en dos cuentas IMAP, agrupar familias técnicas y medir features discriminativas.

El **analizador** (`analyze.php`) es **solo lectura**: no marca correos como leídos (`FT_PEEK` + `OP_READONLY`).

El **borrado** es un CLI aparte (`delete.php`) con dry-run por defecto y confirmación obligatoria.

## Requisitos

- PHP 8.2+ con extensiones: `imap`, `mbstring`, `sqlite3`

## Configuración

```bash
cp .env.example .env
# completar IMAP1_* e IMAP2_*
```

Variables principales:

- `IMAP1_HOST`, `IMAP1_PORT`, `IMAP1_USER`, `IMAP1_PASS`, `IMAP1_FOLDER`
- `IMAP2_HOST`, `IMAP2_PORT`, `IMAP2_USER`, `IMAP2_PASS`, `IMAP2_FOLDER`
- `IMAP3_*` (opcional, buzones extra para diagnóstico)
- `DAYS_BACK=180`
- `MAX_MESSAGES_PER_ACCOUNT=5000`
- `SAVE_RAW=false`
- `DEBUG_FULL_VALUES=false`

## Ejecución (análisis, solo lectura)

```bash
cd tools/disney-mail-analyzer
php analyze.php
php analyze.php --full
php analyze.php --labels
php analyze.php --save-raw
php analyze.php --days=365
php analyze.php --max=5000
```

## Borrar correos (IMAP write)

Por defecto **no borra nada** (dry-run). Solo muestra From/Subject/Date de los UIDs.

```bash
# Vista previa
php delete.php --account=imap1 --uids=17534,17538

# Borrado real → mueve a papelera (Gmail Trash)
php delete.php --account=imap1 --uids=17534,17538 --confirm=DELETE

# Alternativa: marcar \Deleted + expunge en la carpeta actual
php delete.php --account=imap1 --uids=17534 --mode=expunge --confirm=DELETE
```

Reglas de seguridad:

- Máximo 100 UIDs por ejecución
- Sin `--confirm=DELETE` no modifica el buzón
- `mode=trash` (default) mueve a `[Gmail]/Trash` / Trash detectada
- El analizador no usa esta ruta de escritura

## Reportes

- `output/disney-analysis.html`
- `output/disney-analysis.json`
- `output/disney-analysis.txt`
- `output/cluster_summary.json`
- `output/features.json`
- `output/outliers.json`
- `output/ai_analysis_input.json`
- `output/ai_conclusion.txt`
- `output/logs/analyzer.log`

## Tests

```bash
php tests/run_tests.php
```

## Labels opcionales

Editar `labels.json`:

```json
{
  "imap1:12345": "login",
  "imap2:88771": "password_reset"
}
```

Luego: `php analyze.php --labels`
