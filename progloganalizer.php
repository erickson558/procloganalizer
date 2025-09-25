<?php
session_start();
error_reporting(E_ALL & ~E_NOTICE);
ini_set("display_errors", 1);
ini_set("memory_limit", "512M");
ini_set("max_execution_time", 300);

function extraerReplyTo($xml) {
    if (preg_match('/<(?:\w+:)?ReplyTo[^>]*>\s*<(?:\w+:)?Address[^>]*>(.*?)<\/(?:\w+:)?Address>/', $xml, $match)) {
        return trim($match[1]);
    }
    return '';
}

function analizarArchivo($ruta) {
    $filas_resultado = array();
    $is_gz = substr($ruta, -3) === '.gz';
    $handle = $is_gz ? gzopen($ruta, 'r') : fopen($ruta, 'r');
    if (!$handle) return array(array(), array());

    $headers = array(); $columnIndex = array(); $primera = true;
    while (($line = $is_gz ? gzgets($handle) : fgets($handle)) !== false) {
        $campos = str_getcsv($line);
        if ($primera) {
            foreach ($campos as $i => $col) {
                $col = trim($col);
                $headers[] = $col;
                $columnIndex[$col] = $i;
            }
            $primera = false;
            continue;
        }
        if (isset($columnIndex['Status']) && trim($campos[$columnIndex['Status']]) === 'FAILED') {
            $fullRequest = isset($columnIndex['FullRequest']) ? $campos[$columnIndex['FullRequest']] : '';
            $replyTo = extraerReplyTo($fullRequest);
            if ($replyTo) {
                $fila = array();
                foreach ($headers as $col) {
                    $fila[$col] = isset($campos[$columnIndex[$col]]) ? $campos[$columnIndex[$col]] : '';
                }
                $fila['ReplyTo_URL'] = $replyTo;
                $filas_resultado[] = $fila;
            }
        }
    }
    $is_gz ? gzclose($handle) : fclose($handle);
    return array($filas_resultado, $headers);
}

function guardarCSV($filas, $headers) {
    $nombre = 'resultado_' . date('Ymd_His') . '.csv';
    $ruta = __DIR__ . '/uploads/' . $nombre;
    $f = fopen($ruta, 'w');
    fputcsv($f, array_merge($headers, array('ReplyTo_URL')));
    foreach ($filas as $fila) {
        $row = array();
        foreach ($headers as $h) $row[] = isset($fila[$h]) ? $fila[$h] : '';
        $row[] = $fila['ReplyTo_URL'];
        fputcsv($f, $row);
    }
    fclose($f);
    return 'uploads/' . $nombre;
}

// 🧹 Mantener solo los últimos 3 archivos resultado_
$upload_dir = __DIR__ . '/uploads';
if (!is_dir($upload_dir)) mkdir($upload_dir);
$archivos = array();
foreach (scandir($upload_dir) as $f) {
    if (strpos($f, 'resultado_') === 0) {
        $ruta = $upload_dir . '/' . $f;
        if (is_file($ruta)) {
            $archivos[filemtime($ruta)] = $ruta;
        }
    }
}
krsort($archivos);
$archivos_a_borrar = array_slice($archivos, 3);
foreach ($archivos_a_borrar as $ruta) @unlink($ruta);
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>📊 Analizador de Proclog CSV/GZ</title>
<style>
    body {
        font-family: Arial, sans-serif;
        margin: 0;
        padding: 0;
        background: #121212;
        color: #f0f0f0;
        overflow-x: hidden;
    }
    h1, h2, h3, p, label {
        text-align: center;
    }
    .container {
        max-width: 90%;
        margin: auto;
        padding: 2rem;
        animation: fadeIn 0.8s ease;
    }
    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(-10px); }
        to { opacity: 1; transform: translateY(0); }
    }
    .card {
        background: #1e1e1e;
        padding: 2rem;
        border-radius: 16px;
        box-shadow: 0 0 18px rgba(255,255,255,0.1);
        transition: all 0.3s ease;
    }
    input[type="file"], input[type="submit"], button {
        padding: 10px;
        border-radius: 10px;
        border: none;
        margin: 10px;
        font-size: 14px;
        transition: all 0.3s;
    }
    input[type="file"] { background: #333; color: white; }
    input[type="submit"], button {
        background: linear-gradient(to right, #4caf50, #45a049);
        color: white;
        cursor: pointer;
    }
    input[type="submit"]:hover, button:hover {
        background: linear-gradient(to right, #66bb6a, #4caf50);
        transform: scale(1.03);
    }
    .progress {
        height: 20px;
        background: #333;
        border-radius: 10px;
        overflow: hidden;
        margin-top: 10px;
    }
    .progress-bar {
        height: 100%;
        width: 0%;
        background: #76ff03;
        transition: width 0.4s ease-in-out;
    }
    table {
        width: 100%;
        border-collapse: collapse;
        margin-top: 1.5rem;
        font-size: 13px;
        table-layout: auto;
        background-color: #181818;
        border-radius: 10px;
        overflow: hidden;
    }
    th, td {
		padding: 8px 10px;
		border: 1px solid #333;
		text-align: left;
		vertical-align: top;
		max-width: 600px; /* Aumentado */
		max-height: 100px;
		overflow-y: auto;
		font-size: 13px;
		word-break: break-word;
		line-height: 1.4;
	}

    th {
        background-color: #2c2c2c;
        position: sticky;
        top: 0;
        z-index: 1;
    }
    input.column-filter {
        width: 100%;
        box-sizing: border-box;
        padding: 3px;
        border-radius: 4px;
        border: 1px solid #555;
        background: #222;
        color: #eee;
    }
    .collapse-content {
        max-height: 50px;
        overflow: hidden;
        position: relative;
    }
    .collapse-content.expanded {
        max-height: none;
    }
    .ver-mas {
        display: block;
        margin-top: 5px;
        font-size: 12px;
        color: #00e5ff;
        cursor: pointer;
        text-align: right;
    }
    .collapse-container {
        position: relative;
    }
</style>
<script>
    function aplicarFiltros() {
        var filtros = document.querySelectorAll(".column-filter");
        var filas = document.querySelectorAll("tbody tr");
        filas.forEach(function(fila) {
            var mostrar = true;
            filtros.forEach(function(filtro, index) {
                var valor = filtro.value.toLowerCase();
                var celda = fila.cells[index];
                if (valor && celda && celda.textContent.toLowerCase().indexOf(valor) === -1) {
                    mostrar = false;
                }
            });
            fila.style.display = mostrar ? "" : "none";
        });
    }

    function toggleCollapse(btn) {
        var content = btn.previousElementSibling;
        if (content.classList.contains("expanded")) {
            content.classList.remove("expanded");
            btn.textContent = "Ver más";
        } else {
            content.classList.add("expanded");
            btn.textContent = "Ocultar";
        }
    }
</script>
</head>
<body>
<div class="container">
    <h1>📂 Analizador de TimeOut en Proclog CSV/GZ</h1>
    <div class="card" style="text-align: center;">
        <form method="post" enctype="multipart/form-data">
            <label>Selecciona un archivo .csv o .csv.gz:</label><br>
            <input type="file" name="archivo" required>
            <br><input type="submit" name="analizar" value="🔍 Analizar Archivo">
        </form>
        <hr>
<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['archivo'])) {
    $tmp = $_FILES['archivo']['tmp_name'];
    $nombre = basename($_FILES['archivo']['name']);
    $destino = __DIR__ . '/uploads/' . $nombre;
    move_uploaded_file($tmp, $destino);

    echo "<p>✅ Archivo recibido correctamente: <b>$nombre</b></p>";
    echo "<div class='progress'><div class='progress-bar' style='width: 10%'></div></div>";
    flush(); ob_flush(); sleep(1);

    list($filas, $headers) = analizarArchivo($destino);

    echo "<script>document.querySelector('.progress-bar').style.width = '70%';</script>";
    flush(); ob_flush(); sleep(1);

    if (count($filas) === 0) {
        echo "<p>⚠️ No se encontraron registros con Status=FAILED y ReplyTo.</p>";
    } else {
        $csv_generado = guardarCSV($filas, $headers);
        echo "<p>🔍 Registros encontrados: <b>" . count($filas) . "</b></p>";
        echo "<p>⬇️ <a href='$csv_generado' download>Descargar CSV generado</a></p>";

        echo "<form method='post'><input type='hidden' name='descargar_excel' value='$csv_generado'>
              <button type='submit'>📥 Exportar a Excel</button></form>";

        echo "<form method='post'><input type='hidden' name='descargar_pdf' value='$csv_generado'>
              <button type='submit'>🧾 Exportar a PDF</button></form>";

        echo "<script>document.querySelector('.progress-bar').style.width = '100%';</script>";

        echo "<div style='overflow-x:auto'><table><thead><tr>";
        foreach ($headers as $col) echo "<th>" . htmlspecialchars($col) . "</th>";
        echo "<th>ReplyTo_URL</th></tr><tr>";
        foreach ($headers as $col) echo "<th><input class='column-filter' onkeyup='aplicarFiltros()'></th>";
        echo "<th><input class='column-filter' onkeyup='aplicarFiltros()'></th></tr></thead><tbody>";

        foreach ($filas as $fila) {
            echo "<tr>";
            foreach ($headers as $col) {
                if (strtolower($col) == 'fullrequest' && strlen($fila[$col]) > 30) {
                    $contenido = htmlspecialchars($fila[$col]);
                    echo "<td><div class='collapse-container'>
                            <div class='collapse-content'>$contenido</div>
                            <span class='ver-mas' onclick='toggleCollapse(this)'>Ver más</span>
                          </div></td>";
                } else {
                    echo "<td>" . htmlspecialchars($fila[$col]) . "</td>";
                }
            }
            echo "<td>" . htmlspecialchars($fila['ReplyTo_URL']) . "</td>";
            echo "</tr>";
        }

        echo "</tbody></table></div>";
    }
}
?>
<hr>
<h3>📁 Últimos archivos subidos:</h3>
<div style="text-align:center;">
    <ul style="list-style:none; padding:0;">
<?php
$ultimos = array_reverse(array_filter(scandir($upload_dir), function($f) {
    return preg_match('/^resultado_.*\.csv$/', $f);
}));
$contador = 0;
foreach ($ultimos as $f) {
    echo "<li><a href='uploads/$f' download>$f</a></li>";
    if (++$contador >= 3) break;
}
?>
    </ul>
</div>
</div> <!-- card -->
</div> <!-- container -->
</body>
</html>
