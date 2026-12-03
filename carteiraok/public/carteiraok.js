/* Carteiraok – comportamentos simples do painel (sem bibliotecas). */
( function () {
	'use strict';

	// Pede confirmação antes de apagar/esconder.
	document.addEventListener( 'click', function ( ev ) {
		var b = ev.target.closest( '[data-confirma]' );
		if ( b && ! window.confirm( b.getAttribute( 'data-confirma' ) ) ) {
			ev.preventDefault();
		}
	} );

	// Envio para a IA: mostra que está lendo e evita clique duplo (cada clique gastaria uma leitura).
	document.addEventListener( 'submit', function ( ev ) {
		var b = ev.target.querySelector( 'button[data-lendo]' );
		if ( b ) {
			if ( b.disabled ) {
				ev.preventDefault();
				return;
			}
			b.disabled = true;
			b.textContent = b.getAttribute( 'data-lendo' );
		}
	} );

	// Tela "Lendo…": recarrega sozinha até a leitura terminar.
	var lendo = document.querySelector( '[data-recarregar]' );
	if ( lendo ) {
		setTimeout( function () { window.location.reload(); }, 1000 * parseInt( lendo.getAttribute( 'data-recarregar' ), 10 ) );
	}

	// Arquivo escolhido: mostra o nome no botão.
	document.addEventListener( 'change', function ( ev ) {
		if ( ev.target.matches && ev.target.matches( '.cok-arquivo input[type=file]' ) && ev.target.files.length ) {
			ev.target.nextElementSibling.textContent = '📎 ' + ev.target.files[ 0 ].name;
		}
		// Conferência: item desmarcado fica apagado.
		if ( ev.target.matches && ev.target.matches( '.cok-conf-incluir input' ) ) {
			ev.target.closest( '.cok-conf-item' ).classList.toggle( 'cok-desmarcado', ! ev.target.checked );
		}
	} );

	// Grade do ano: abre e fecha os subgrupos.
	document.addEventListener( 'click', function ( ev ) {
		var linha = ev.target.closest( 'tr.cok-abre' );
		if ( ! linha ) {
			return;
		}
		var id = linha.getAttribute( 'data-grupo' );
		var aberto = linha.classList.toggle( 'aberto' );
		document.querySelectorAll( 'tr[data-pai="' + id + '"]' ).forEach( function ( tr ) {
			tr.hidden = ! aberto;
		} );
	} );

	// Copiar link do convite ao tocar.
	document.addEventListener( 'focusin', function ( ev ) {
		if ( ev.target.classList && ev.target.classList.contains( 'cok-copiar' ) ) {
			ev.target.select();
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( ev.target.value ).catch( function () {} );
			}
		}
	} );

	document.querySelectorAll( 'form.cok-form' ).forEach( function ( form ) {
		var grupos = form.querySelector( 'select.cok-grupos' );
		var meios = form.querySelector( 'select.cok-meios' );
		var soCartao = form.querySelector( '.cok-so-cartao' );

		// Só mostra os grupos do tipo escolhido (saída, entrada, investimento).
		function filtrarGrupos() {
			if ( ! grupos ) {
				return;
			}
			var marcado = form.querySelector( 'input[name="tipo"]:checked' );
			var tipo = marcado ? marcado.value : 'saida';
			grupos.querySelectorAll( 'optgroup' ).forEach( function ( og ) {
				var mostra = og.getAttribute( 'data-tipo' ) === tipo;
				og.hidden = ! mostra;
				og.disabled = ! mostra;
			} );
			var sel = grupos.options[ grupos.selectedIndex ];
			if ( sel && sel.parentNode.tagName === 'OPTGROUP' && sel.parentNode.disabled ) {
				grupos.value = '';
			}
		}

		// Parcelas só aparecem quando o pagamento é no cartão.
		function verCartao() {
			if ( ! soCartao || ! meios ) {
				return;
			}
			var op = meios.options[ meios.selectedIndex ];
			soCartao.hidden = ! ( op && op.getAttribute( 'data-tipo' ) === 'cartao' );
		}

		// Cadastro de meio: dias da fatura só para cartão.
		var cad = form.querySelector( '.cok-so-cartao-cad' );
		function verCad() {
			var m = form.querySelector( 'input[name="tipo"]:checked' );
			if ( cad && m ) {
				cad.hidden = m.value !== 'cartao';
			}
			var inst = form.querySelector( '.cok-so-instituicao' );
			if ( inst && m ) {
				inst.hidden = m.value === 'dinheiro';
			}
			var banco = form.querySelector( '.cok-so-banco-cad' );
			if ( banco && m ) {
				banco.hidden = m.value === 'cartao';
			}
		}

		// Textos e partes que só valem para um tipo (ex.: "Cai em" na entrada, "Pago com" na saída).
		function verTipo() {
			var marcado = form.querySelector( 'input[name="tipo"]:checked' );
			if ( ! marcado ) {
				return;
			}
			form.querySelectorAll( '[data-so-tipo]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-so-tipo' ).split( ' ' ).indexOf( marcado.value ) < 0;
			} );
		}

		// Atalhos da entrada fixa: preenchem nome, repetição e mês.
		form.querySelectorAll( '.cok-chip' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				var nome = form.querySelector( 'input[name="descricao"]' );
				var freq = form.querySelector( 'select[name="frequencia"]' );
				var ini = form.querySelector( 'input[name="inicio"]' );
				if ( nome ) {
					nome.value = b.getAttribute( 'data-nome' );
				}
				if ( freq ) {
					freq.value = b.getAttribute( 'data-freq' );
				}
				var mes = parseInt( b.getAttribute( 'data-mes' ), 10 );
				if ( ini && mes ) {
					var hoje = new Date();
					var ano = hoje.getFullYear() + ( mes < hoje.getMonth() + 1 ? 1 : 0 );
					ini.value = ano + '-' + ( mes < 10 ? '0' : '' ) + mes;
				}
				form.querySelectorAll( '.cok-chip' ).forEach( function ( x ) {
					x.classList.toggle( 'cok-chip-on', x === b );
				} );
				var valor = form.querySelector( 'input[name="valor"]' );
				if ( valor ) {
					valor.focus();
				}
			} );
		} );

		form.querySelectorAll( 'input[name="tipo"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				verTipo();
				filtrarGrupos();
				verCad();
			} );
		} );
		if ( meios ) {
			meios.addEventListener( 'change', verCartao );
		}
		filtrarGrupos();
		verCartao();
		verCad();
		verTipo();
	} );

	// Escolher o banco na lista preenche o apelido, se ainda estiver vazio.
	document.querySelectorAll( '.cok-bancos-lista input[type="radio"]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			var f = r.form;
			var ap = f && f.querySelector( 'input[name="apelido"]' );
			if ( ap && ! ap.value && r.dataset.nome ) {
				ap.value = r.dataset.nome + ' ';
				ap.focus();
			}
		} );
	} );
} )();
