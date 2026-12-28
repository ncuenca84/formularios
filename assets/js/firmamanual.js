/**
 * Firma manual de PDFs (firmamanual.php).
 *
 * La hoja se dibuja en pantalla con pdf.js y la persona ARRASTRA un recuadro
 * sobre ella para elegir exactamente dónde va su firma (como Adobe Acrobat o
 * FirmaEC). Ese recuadro se convierte a puntos PDF y se manda al servidor.
 *
 * El .p12 y su clave se procesan SOLO en este navegador (ArconelFirma /
 * node-forge); al servidor viajan únicamente el PDF y la firma ya hecha.
 */
(function () {
    'use strict';
    var API = 'firmamanual_api.php';
    var csrf = document.body.getAttribute('data-csrf');
    var docId = null;

    var $ = function (id) { return document.getElementById(id); };
    var msg = $('mensajes');

    // --- estado del lienzo / pdf.js -------------------------------------
    var pdfDoc = null;         // documento pdf.js en memoria
    var viewport = null;       // viewport de la página mostrada (coords CSS)
    var paginaActual = 1;
    var rectPdf = null;        // [x1,y1,x2,y2] en PUNTOS PDF para el servidor
    var dibujando = false, x0 = 0, y0 = 0;

    if (window.pdfjsLib) {
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdfjs/pdf.worker.min.js';
    }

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

    // ---------------- pdf.js: cargar y pintar la hoja -------------------
    function cargarPdf() {
        if (!window.pdfjsLib) {
            aviso('No se pudo cargar el visor de PDF. Recargue la página con Ctrl+F5.', 'error');
            return Promise.reject(new Error('pdfjs'));
        }
        $('lienzoCargando').style.display = 'flex';
        return fetch(API + '?op=ver&d=' + encodeURIComponent(docId) + '&ts=' + Date.now())
            .then(function (r) { return r.arrayBuffer(); })
            .then(function (buf) { return pdfjsLib.getDocument({ data: new Uint8Array(buf) }).promise; })
            .then(function (doc) { pdfDoc = doc; return pintarPagina(paginaActual); });
    }

    function pintarPagina(n) {
        if (!pdfDoc) { return Promise.resolve(); }
        paginaActual = Math.min(Math.max(1, n), pdfDoc.numPages);
        quitarRecuadro();
        return pdfDoc.getPage(paginaActual).then(function (page) {
            var cont = $('lienzoCont');
            var base = page.getViewport({ scale: 1 });
            var dispW = Math.max(240, cont.clientWidth || 600);
            var escala = dispW / base.width;
            if (base.height * escala > 920) { escala = 920 / base.height; }  // no tan alto
            viewport = page.getViewport({ scale: escala });

            var canvas = $('lienzo');
            var dpr = window.devicePixelRatio || 1;
            canvas.width = Math.floor(viewport.width * dpr);
            canvas.height = Math.floor(viewport.height * dpr);
            canvas.style.width = viewport.width + 'px';
            canvas.style.height = viewport.height + 'px';
            cont.style.width = viewport.width + 'px';
            cont.style.height = viewport.height + 'px';

            var ctx = canvas.getContext('2d');
            return page.render({
                canvasContext: ctx,
                viewport: viewport,
                transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : null
            }).promise;
        }).then(function () {
            $('lienzoCargando').style.display = 'none';
            estado('Arrastre sobre la hoja para dibujar el recuadro de su firma.');
        });
    }

    function estado(txt) { $('estadoRecuadro').textContent = txt; }

    // ---------------- dibujar el recuadro sobre la hoja ----------------
    function puntoEn(ev) {
        var r = $('lienzo').getBoundingClientRect();
        var cx = (ev.touches ? ev.touches[0].clientX : ev.clientX) - r.left;
        var cy = (ev.touches ? ev.touches[0].clientY : ev.clientY) - r.top;
        return {
            x: Math.min(Math.max(0, cx), viewport.width),
            y: Math.min(Math.max(0, cy), viewport.height)
        };
    }

    function mostrarRecuadro(izq, arr, an, al) {
        var box = $('recuadro');
        box.style.left = izq + 'px';
        box.style.top = arr + 'px';
        box.style.width = an + 'px';
        box.style.height = al + 'px';
        box.style.display = 'block';
    }

    function quitarRecuadro() {
        $('recuadro').style.display = 'none';
        $('btnBorrarRecuadro').disabled = true;
        rectPdf = null;
    }

    // Convierte el recuadro (px CSS del lienzo) a PUNTOS PDF y lo deja listo.
    function fijarRecuadro(izq, arr, an, al) {
        var minW = 120 / viewport.scale, minH = 40 / viewport.scale;   // mínimo legible
        // asegurar tamaño mínimo sin salir del lienzo
        if (an < minW * viewport.scale) { an = minW * viewport.scale; }
        if (al < minH * viewport.scale) { al = minH * viewport.scale; }
        if (izq + an > viewport.width) { izq = viewport.width - an; }
        if (arr + al > viewport.height) { arr = viewport.height - al; }
        izq = Math.max(0, izq); arr = Math.max(0, arr);
        mostrarRecuadro(izq, arr, an, al);

        // esquinas -> puntos PDF (convertToPdfPoint entiende rotación y origen)
        var p1 = viewport.convertToPdfPoint(izq, arr);          // arriba-izq (CSS)
        var p2 = viewport.convertToPdfPoint(izq + an, arr + al); // abajo-der (CSS)
        rectPdf = [Math.min(p1[0], p2[0]), Math.min(p1[1], p2[1]),
                   Math.max(p1[0], p2[0]), Math.max(p1[1], p2[1])];
        $('btnBorrarRecuadro').disabled = false;
        estado('Recuadro listo en la página ' + paginaActual + '. Puede firmar o volver a dibujarlo.');
    }

    function onDown(ev) {
        if (!viewport) { return; }
        ev.preventDefault();
        var p = puntoEn(ev);
        dibujando = true; x0 = p.x; y0 = p.y;
        mostrarRecuadro(x0, y0, 1, 1);
    }
    function onMove(ev) {
        if (!dibujando) { return; }
        ev.preventDefault();
        var p = puntoEn(ev);
        mostrarRecuadro(Math.min(x0, p.x), Math.min(y0, p.y),
                        Math.abs(p.x - x0), Math.abs(p.y - y0));
    }
    function onUp(ev) {
        if (!dibujando) { return; }
        dibujando = false;
        var p = puntoEn(ev.changedTouches ? { clientX: ev.changedTouches[0].clientX,
                                              clientY: ev.changedTouches[0].clientY } : ev);
        var an = Math.abs(p.x - x0), al = Math.abs(p.y - y0);
        if (an < 6 && al < 6) {
            // solo un toque: recuadro estándar (180x61 pt) centrado en el punto
            var w = 180 * viewport.scale, h = 61 * viewport.scale;
            fijarRecuadro(x0 - w / 2, y0 - h / 2, w, h);
        } else {
            fijarRecuadro(Math.min(x0, p.x), Math.min(y0, p.y), an, al);
        }
    }

    (function enlazarLienzo() {
        var cont = $('lienzoCont');
        cont.addEventListener('mousedown', onDown);
        window.addEventListener('mousemove', onMove);
        window.addEventListener('mouseup', onUp);
        cont.addEventListener('touchstart', onDown, { passive: false });
        cont.addEventListener('touchmove', onMove, { passive: false });
        cont.addEventListener('touchend', onUp);
        $('btnBorrarRecuadro').addEventListener('click', function () {
            quitarRecuadro();
            estado('Arrastre sobre la hoja para dibujar el recuadro de su firma.');
        });
    })();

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
                sel.value = String(d.paginas);   // por defecto, la última página
                paginaActual = d.paginas;
                $('pasoSubir').style.display = 'none';
                $('pasoFirmar').style.display = 'block';
                if (d.firmas > 0) {
                    aviso('Documento listo. Ya tiene ' + d.firmas + ' firma(s); la suya se agregará.', 'info');
                } else {
                    sinAviso();
                }
                cargarPdf().catch(function () {
                    aviso('No se pudo mostrar la hoja para dibujar la firma. Recargue con Ctrl+F5.', 'error');
                });
            })
            .catch(function () { btn.disabled = false; aviso('Error de conexión. Intente de nuevo.', 'error'); });
    });

    $('pagina').addEventListener('change', function () {
        pintarPagina(parseInt(this.value, 10));
    });

    // ---------------- Paso 2: firmar ----------------
    $('btnFirmar').addEventListener('click', function () {
        var clave = $('clave').value;
        if (!rectPdf) { aviso('Primero dibuje sobre la hoja el recuadro donde irá su firma.', 'error'); return; }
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
                    pagina: paginaActual,
                    rect: rectPdf,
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
                cargarPdf();   // recargar la hoja ya con el sello recién puesto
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
        aviso('La siguiente persona: dibuje el recuadro de su sello y firme con su propio .p12.', 'info');
    });

    $('btnNuevo').addEventListener('click', function () { location.reload(); });
})();
