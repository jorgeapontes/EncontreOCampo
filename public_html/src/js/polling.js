// src/js/polling.js
// Verificação periódica ("polling") econômica para as listas de conversas e afins.
//
//   const p = EOCPolling(verificar, { minimo: 8000 });
//   p.iniciar();          // primeira verificação depois de "minimo" (ou p.iniciar(0))
//   p.agora();            // verifica já e volta ao ritmo rápido (ex.: depois de uma ação)
//
// "verificar" é uma função que devolve uma Promise:
//   - resolve com true  -> houve novidade: volta a perguntar no ritmo mínimo;
//   - resolve com false -> nada mudou: espaça a próxima (x1,5, até "maximo");
//   - rejeita (erro)    -> espera o dobro a cada falha seguida (até "erroMaximo").
//
// Sempre um ciclo só (setTimeout encadeado, nunca setInterval), e nada roda com a aba
// escondida: ao voltar para a aba, verifica na hora.
(function () {
    'use strict';

    window.EOCPolling = function (verificar, opcoes) {
        const o = Object.assign({ minimo: 8000, maximo: 60000, fator: 1.5, erroMaximo: 120000 }, opcoes || {});
        let intervalo = o.minimo;
        let falhas = 0;
        let timer = null;
        let rodando = false;
        let parado = false;

        function agendar(ms) {
            clearTimeout(timer);
            timer = null;
            if (parado || document.hidden) return; // volta pelo visibilitychange
            timer = setTimeout(rodar, ms);
        }

        function rodar() {
            timer = null;
            if (rodando || parado || document.hidden) return;
            rodando = true;
            let promessa;
            try {
                promessa = Promise.resolve(verificar());
            } catch (e) {
                promessa = Promise.reject(e);
            }
            promessa.then(function (novidade) {
                falhas = 0;
                intervalo = novidade ? o.minimo : Math.min(Math.round(intervalo * o.fator), o.maximo);
            }, function () {
                falhas++;
                intervalo = Math.min(o.minimo * Math.pow(2, falhas), o.erroMaximo);
            }).then(function () {
                rodando = false;
                agendar(intervalo);
            });
        }

        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                clearTimeout(timer);
                timer = null;
            } else {
                intervalo = o.minimo;
                rodar();
            }
        });

        return {
            iniciar: function (atraso) { agendar(atraso === undefined ? o.minimo : atraso); },
            agora: function () { intervalo = o.minimo; clearTimeout(timer); timer = null; rodar(); },
            parar: function () { parado = true; clearTimeout(timer); timer = null; },
            intervaloAtual: function () { return intervalo; }
        };
    };
})();
