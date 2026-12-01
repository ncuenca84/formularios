/**
 * Firma manual de PDFs (firmamanual.php).
 * El .p12 y su clave se procesan SOLO en este navegador (ArconelFirma /
 * node-forge); al servidor viajan unicamente el PDF y la firma ya hecha.
 */
(function () {
    'use strict';
    var API = 'firmamanual_api.php';
    var csrf = document.body.getAttribute('data-csrf');
    var docId = null;

    var $ = function (id) { return document.getElementById(id); };
    var msg = $('mensajes');

    function aviso(texto, tipo) {
        msg.className = 'alerta ' + (tipo || 'info');
        msg.textContent = texto;
        msg.style.display = 'block';
        msg.scrollIntoView({ block: 'nearest' });
    }
    function sinAviso() { msg.style.display = 'none'; }

    function b64aBytes(b64) {
        var bin = atob(b64);
        var u = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) { u[i] = bin.charCodeAt(i); }
        return u.buffer;
    }

    function leerArchivo(input) {
        return new Promise(function (res, rej) {
            var f = input.files && input.files[0];
            if (!f) { rej(new Error('sin archivo')); return; }
            var r = new FileReader();
            r.onload = function () { res(r.result); };
            r.onerror = function () { rej(new Error('No se pudo leer el archivo.')); };
            r.readAsArrayBuffer(f);
        });
    }

    function postJson(op, datos) {
        datos.csrf = csrf;
        return fetch(API + '?op=' + op, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(datos)
        }).then(function (r) { return r.json(); });
    }

    function refrescarMarco() {
        $('marco').src = API + '?op=ver&d=' + encodeURIComponent(docId) + '&ts=' + Date.now();
    }

    // ---------------- Paso 1: subir el PDF ----------------
    $('btnSubir').addEventListener('click', function () {
        var inp = $('pdf');
        if (!inp.files || !inp.files[0]) { aviso('Seleccione el archivo PDF.', 'error'); return; }
        var fd = new FormData();
        fd.append('csrf', csrf);
        fd.append('pdf', inp.files[0]);
        this.disabled = true;
        aviso('Subiendo y revisando el documento…', 'info');
        var btn = this;
        fetch(API + '?op=subir', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                btn.disabled = false;
                if (!d.ok) { aviso(d.mensaje || 'No se pudo subir.', 'error'); return; }
                docId = d.id;
                var sel = $('pagina');
                sel.innerHTML = '';
                for (var i = 1; i <= d.paginas; i++) {
                    var o = document.createElement('option');
                    o.value = i;
                    o.textContent = i + ' de ' + d.paginas;
                    sel.appendChild(o);
                }
                sel.value = String(d.paginas);   // por defecto, la ultima pagina
                $('pasoSubir').style.display = 'none';
                $('pasoFirmar').style.display = 'block';
                refrescarMarco();
                if (d.firmas > 0) {
                    aviso('Documento listo. Ya tiene ' + d.firmas + ' firma(s); la suya se agregará.', 'info');
                } else {
                    sinAviso();
                }
            })
            .catch(function () { btn.disabled = false; aviso('Error de conexión. Intente de nuevo.', 'error'); });
    });

    // ---------------- Paso 2: firmar ----------------
    $('btnFirmar').addEventListener('click', function () {
        var clave = $('clave').value;
        if (!$('p12').files[0]) { aviso('Seleccione su archivo .p12.', 'error'); return; }
        if (!clave) { aviso('Escriba la clave de su archivo de firma.', 'error'); return; }
        var btn = this;
        btn.disabled = true;
        aviso('Leyendo su certificado…', 'info');
        var p12Bytes = null;
        leerArchivo($('p12'))
            .then(function (buf) {
                p12Bytes = buf;
                var insp = ArconelFirma.inspeccionar({ p12Bytes: p12Bytes, clave: clave });
                if (!insp.ok) { throw new Error(insp.mensaje); }
                aviso('Preparando el documento para la firma de ' + insp.certificado.cn + '…', 'info');
                return postJson('preparar', {
                    id: docId,
                    pagina: parseInt($('pagina').value, 10),
                    posicion: $('posicion').value,
                    nombre: insp.certificado.cn,
                    cedula: insp.certificado.cedula || ''
                });
            })
            .then(function (d) {
                if (!d.ok) { throw new Error(d.mensaje); }
                aviso('Firmando en su navegador…', 'info');
                var r = ArconelFirma.firmar({ p12Bytes: p12Bytes, clave: clave, datos: b64aBytes(d.bytesB64) });
                if (!r.ok) { throw new Error(r.mensaje); }
                return postJson('completar', { id: docId, firmaHex: r.firmaHex });
            })
            .then(function (d) {
                btn.disabled = false;
                if (!d.ok) { throw new Error(d.mensaje); }
                sinAviso();
                $('clave').value = '';
                $('resumenFirmas').textContent = d.mensaje;
                $('btnDescargar').href = API + '?op=descargar&d=' + encodeURIComponent(docId);
                $('resultado').style.display = 'block';
                $('resultado').scrollIntoView({ block: 'nearest' });
                refrescarMarco();
            })
            .catch(function (e) {
                btn.disabled = false;
                aviso(String(e && e.message || e), 'error');
            });
    });

    $('btnOtra').addEventListener('click', function () {
        $('resultado').style.display = 'none';
        $('p12').value = '';
        $('clave').value = '';
        aviso('La siguiente persona puede elegir la posición de su sello y firmar.', 'info');
    });

    $('btnNuevo').addEventListener('click', function () { location.reload(); });
})();
