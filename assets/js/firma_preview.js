/**
 * Vista previa del acta en la página de firma (firmar.php), dibujada como
 * IMÁGENES con pdf.js. No se entrega el PDF para descarga: el servidor solo lo
 * sirve a esta vista (cabecera X-Acta-Preview), así nadie puede bajarlo, firmarlo
 * por fuera en FirmaEC y romper el circuito. La copia oficial llega por correo
 * cuando el trámite se completa.
 */
(function () {
    'use strict';
    var cont = document.getElementById('actaVista');
    if (!cont) { return; }
    if (!window.pdfjsLib) {
        cont.innerHTML = '<p class="nota">No se pudo mostrar el acta: use un navegador actualizado (Chrome, Edge o Firefox recientes).</p>';
        return;
    }
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdfjs/pdf.worker.min.js';
    var src = cont.getAttribute('data-src');

    fetch(src, { headers: { 'X-Acta-Preview': '1' } })
        .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.arrayBuffer(); })
        .then(function (buf) { return pdfjsLib.getDocument({ data: new Uint8Array(buf) }).promise; })
        .then(function (pdf) {
            cont.innerHTML = '';
            var n = 1;
            (function pintar() {
                if (n > pdf.numPages) { return; }
                pdf.getPage(n).then(function (page) {
                    var ancho = Math.max(240, cont.clientWidth || 600);
                    var base = page.getViewport({ scale: 1 });
                    var escala = Math.min(ancho / base.width, 1.6);
                    var vp = page.getViewport({ scale: escala });
                    var c = document.createElement('canvas');
                    var dpr = window.devicePixelRatio || 1;
                    c.width = Math.floor(vp.width * dpr);
                    c.height = Math.floor(vp.height * dpr);
                    c.className = 'acta-pagina';
                    c.style.width = '100%';
                    c.style.maxWidth = vp.width + 'px';
                    c.style.height = 'auto';
                    c.style.display = 'block';
                    c.style.margin = '0 auto 12px';
                    c.style.border = '1px solid #cdd';
                    c.style.boxShadow = '0 1px 5px rgba(0,0,0,.12)';
                    cont.appendChild(c);
                    page.render({
                        canvasContext: c.getContext('2d'),
                        viewport: vp,
                        transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : null
                    }).promise.then(function () { n++; pintar(); });
                });
            })();
        })
        .catch(function () {
            cont.innerHTML = '<p class="nota">No se pudo mostrar el acta en este momento. Recargue la página; '
                + 'si el problema sigue, escriba a la DTIC.</p>';
        });
})();
