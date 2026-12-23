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
		if ( ! linha || ev.target.closest( 'td.cok-cel' ) ) {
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
		var parcelado = form.querySelector( '.cok-parcelado' );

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

		// Parcelas: em qualquer saída. Some se a conta repete; a explicação muda se é no cartão.
		function verCartao() {
			if ( ! parcelado ) {
				return;
			}
			var freq = form.querySelector( 'select[name="frequencia"]' );
			var num = parcelado.querySelector( 'input[name="parcelas"]' );
			var op = meios ? meios.options[ meios.selectedIndex ] : null;
			var cartao = !! ( op && op.getAttribute( 'data-tipo' ) === 'cartao' );
			parcelado.hidden = !! ( freq && freq.value );
			parcelado.querySelector( '.cok-parc-mais' ).hidden = ! ( parseInt( num.value, 10 ) > 1 );
			parcelado.querySelector( '.cok-parc-cartao' ).hidden = ! cartao;
			parcelado.querySelector( '.cok-parc-outro' ).hidden = cartao;
			if ( typeof verIntervalo === 'function' ) {
				verIntervalo();
			}
		}
		if ( parcelado ) {
			parcelado.querySelector( 'input[name="parcelas"]' ).addEventListener( 'input', verCartao );
			var fr = form.querySelector( 'select[name="frequencia"]' );
			if ( fr ) {
				fr.addEventListener( 'change', verCartao );
			}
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
				// Dízimo: valor em % das entradas.
				var pct = b.getAttribute( 'data-pct' );
				var radio = form.querySelector( 'input[name="modo"][value="' + ( pct ? 'percentual' : 'fixo' ) + '"]' );
				if ( radio ) {
					radio.checked = true;
					radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
				var campoPct = form.querySelector( 'input[name="percentual"]' );
				if ( pct && campoPct ) {
					campoPct.value = pct;
					return;
				}
				var valor = form.querySelector( 'input[name="valor"]' );
				if ( valor ) {
					valor.focus();
				}
			} );
		} );

		// Lançar: "Repete?" mostra as opções da fixa.
		var repete = form.querySelector( '.cok-so-repete' );
		var freq = form.querySelector( 'select[name="frequencia"]' );
		if ( repete && freq ) {
			var verRepete = function () {
				repete.hidden = ! freq.value;
			};
			freq.addEventListener( 'change', verRepete );
			verRepete();
		}

		// Repete personalizado: "A cada __ dia(s)/semana(s)/mês(es)/ano(s)" só aparece com a opção Personalizado.
		var repCustom = form.querySelector( '.cok-rep-custom' );
		var freqSel = form.querySelector( 'select[name="frequencia"]' );
		if ( repCustom && freqSel ) {
			var verCustom = function () { repCustom.hidden = freqSel.value !== 'custom'; };
			freqSel.addEventListener( 'change', verCustom );
			verCustom();
		}

		// "Até": aceita o mês final, a data exata ou quantas vezes são; calcula, preenche e explica.
		var MESES = [ 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro' ];
		var PASSOS = { mensal: 1, bimestral: 2, trimestral: 3, semestral: 6, anual: 12 };
		function nomeMes( n ) { return MESES[ n % 12 ] + ' de ' + Math.floor( n / 12 ); }
		function mesDe( s ) {
			var m = /^(\d{4})-(\d{1,2})/.exec( s || '' );
			return m && +m[ 2 ] >= 1 && +m[ 2 ] <= 12 ? +m[ 1 ] * 12 + ( +m[ 2 ] - 1 ) : null;
		}
		function inicioDoForm() {
			var d = form.querySelector( 'input[name="data"]' ) || form.querySelector( 'input[name="inicio"]' );
			return d ? mesDe( d.value ) : null;
		}
		// De quanto em quanto tempo repete: { meses: n } ou { dias: n }.
		function repeteDoForm() {
			var f = form.querySelector( 'select[name="frequencia"]' );
			var v = f ? f.value : '';
			if ( PASSOS[ v ] ) { return { meses: PASSOS[ v ], dias: 0 }; }
			if ( v === 'semanal' ) { return { meses: 0, dias: 7 }; }
			if ( v === 'diaria' ) { return { meses: 0, dias: 1 }; }
			if ( v === 'custom' ) {
				var q = Math.max( 1, parseInt( ( form.querySelector( 'input[name="rep_qtd"]' ) || {} ).value, 10 ) || 1 );
				var u = ( form.querySelector( 'select[name="rep_unid"]' ) || {} ).value;
				if ( u === 'dia' ) { return { meses: 0, dias: q }; }
				if ( u === 'semana' ) { return { meses: 0, dias: 7 * q }; }
				return { meses: u === 'ano' ? 12 * q : q, dias: 0 };
			}
			return { meses: 1, dias: 0 };
		}
		// Primeira data: a data do Lançar, ou o dia do mês de início no cadastro de Fixas.
		function dataInicioForm() {
			var d = form.querySelector( 'input[name="data"]' );
			var m = d && /^(\d{4})-(\d{2})-(\d{2})$/.exec( d.value );
			if ( m ) { return new Date( Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ] ) ); }
			var i = form.querySelector( 'input[name="inicio"]' );
			var dia = form.querySelector( 'input[name="dia"]' );
			var n = i ? mesDe( i.value ) : null;
			if ( n === null || ! dia ) { return null; }
			var y = Math.floor( n / 12 ), mm = n % 12;
			var ult = new Date( Date.UTC( y, mm + 1, 0 ) ).getUTCDate();
			return new Date( Date.UTC( y, mm, Math.min( Math.max( 1, parseInt( dia.value, 10 ) || 1 ), ult ) ) );
		}
		function ym( n ) { return Math.floor( n / 12 ) + '-' + ( '0' + ( ( n % 12 ) + 1 ) ).slice( -2 ); }
		function iso( dt ) { return dt.getUTCFullYear() + '-' + ( '0' + ( dt.getUTCMonth() + 1 ) ).slice( -2 ) + '-' + ( '0' + dt.getUTCDate() ).slice( -2 ); }
		function br( dt ) { return ( '0' + dt.getUTCDate() ).slice( -2 ) + '/' + ( '0' + ( dt.getUTCMonth() + 1 ) ).slice( -2 ) + '/' + dt.getUTCFullYear(); }
		var fimCampo = form.querySelector( 'input[data-fim]' );
		if ( fimCampo ) {
			var fimRes = form.querySelector( '.cok-fim-res' );
			var fimInfo = form.querySelector( '.cok-info' );
			var fimBalao = form.querySelector( '.cok-balao' );
			var mostrarFim = function ( texto, erro ) {
				fimRes.textContent = texto;
				fimRes.classList.toggle( 'cok-erro-txt', !! erro );
			};
			var calcularFimDias = function ( t, trocar, dias ) {
				var d0 = dataInicioForm();
				var m0 = /^(\d{4})-(\d{2})-(\d{2})$/.exec( t );
				var m = /^(\d{4})-(\d{1,2})$/.exec( t );
				var m2 = /^(\d{1,2})\s*[\/.-]\s*(\d{4})$/.exec( t );
				var m3 = /^(\d{1,3})\s*(m[eê]s(?:es)?|parcelas?|vezes|x)?$/.exec( t );
				var fimD = null;
				if ( m0 ) {
					fimD = new Date( Date.UTC( +m0[ 1 ], +m0[ 2 ] - 1, +m0[ 3 ] ) );
				} else if ( m || ( m2 && +m2[ 1 ] >= 1 && +m2[ 1 ] <= 12 ) ) {
					var nm = m ? mesDe( t ) : +m2[ 2 ] * 12 + ( +m2[ 1 ] - 1 );
					fimD = new Date( Date.UTC( Math.floor( nm / 12 ), ( nm % 12 ) + 1, 0 ) );
				} else if ( m3 && d0 && +m3[ 1 ] >= 1 ) {
					if ( m3[ 2 ] && m3[ 2 ].charAt( 0 ) === 'm' ) {
						var nn = d0.getUTCFullYear() * 12 + d0.getUTCMonth() + ( +m3[ 1 ] - 1 );
						fimD = new Date( Date.UTC( Math.floor( nn / 12 ), ( nn % 12 ) + 1, 0 ) );
					} else {
						fimD = new Date( d0.getTime() + ( +m3[ 1 ] - 1 ) * dias * 86400000 );
						if ( trocar ) { fimCampo.value = iso( fimD ); }
					}
				}
				if ( ! fimD ) {
					mostrarFim( m3 && ! d0 ? 'Preencha antes a data da 1ª vez.' : 'Não entendi. Digite a data ou o mês do fim (ex.: 2030-12) ou quantas vezes são (ex.: 52).', true );
					return;
				}
				if ( d0 && fimD < d0 ) {
					mostrarFim( 'Essa data é antes do início. Confira as datas.', true );
					return;
				}
				mostrarFim( d0 ? ( Math.floor( ( fimD - d0 ) / ( dias * 86400000 ) ) + 1 ) + ' vezes, de ' + br( d0 ) + ' a ' + br( fimD ) + '.' : 'Termina em ' + br( fimD ) + '.' );
			};
			var calcularFim = function ( trocar ) {
				var t = fimCampo.value.trim().toLowerCase();
				var ini = inicioDoForm();
				var rp = repeteDoForm();
				if ( ! t ) {
					mostrarFim( '' );
					return;
				}
				if ( rp.dias ) {
					calcularFimDias( t, trocar, rp.dias );
					return;
				}
				var passo = rp.meses || 1;
				var fim = null;
				var m = /^(\d{4})-(\d{1,2})/.exec( t );
				var m2 = /^(\d{1,2})\s*[\/.-]\s*(\d{4})$/.exec( t );
				var m3 = /^(\d{1,3})\s*(m[eê]s(?:es)?|parcelas?|vezes|x)?$/.exec( t );
				if ( m ) {
					fim = mesDe( t );
				} else if ( m2 && +m2[ 1 ] >= 1 && +m2[ 1 ] <= 12 ) {
					fim = +m2[ 2 ] * 12 + ( +m2[ 1 ] - 1 );
				} else if ( m3 && ini !== null && +m3[ 1 ] >= 1 ) {
					var corrido = m3[ 2 ] && m3[ 2 ].charAt( 0 ) === 'm';
					fim = ini + ( corrido ? +m3[ 1 ] - 1 : ( +m3[ 1 ] - 1 ) * passo );
				}
				if ( fim === null ) {
					mostrarFim( m3 && ini === null ? 'Preencha antes a data da 1ª parcela.' : 'Não entendi. Digite o mês da última parcela (ex.: 2030-12) ou quantas parcelas são (ex.: 60).', true );
					return;
				}
				if ( trocar ) {
					fimCampo.value = ym( fim );
				}
				if ( ini !== null && fim < ini ) {
					mostrarFim( 'Esse mês é antes do início. Confira as datas.', true );
					return;
				}
				var resumo = 'A última parcela cai em ' + nomeMes( fim ) + '.';
				if ( ini !== null ) {
					var n = Math.floor( ( fim - ini ) / passo ) + 1;
					resumo = ( n > 1 ? n + ' parcelas' : '1 parcela' ) + ', de ' + nomeMes( ini ) + ' a ' + nomeMes( fim ) + '.';
				}
				mostrarFim( resumo );
			};
			fimCampo.addEventListener( 'change', function () { calcularFim( true ); } );
			fimCampo.addEventListener( 'input', function () { calcularFim( false ); } );
			[ 'input[name="data"]', 'input[name="inicio"]', 'input[name="dia"]', 'select[name="frequencia"]', 'input[name="rep_qtd"]', 'select[name="rep_unid"]' ].forEach( function ( q ) {
				var el = form.querySelector( q );
				if ( el ) {
					el.addEventListener( 'change', function () { calcularFim( false ); } );
					el.addEventListener( 'input', function () { calcularFim( false ); } );
				}
			} );
			fimInfo.addEventListener( 'click', function () {
				fimBalao.hidden = ! fimBalao.hidden;
				fimInfo.setAttribute( 'aria-expanded', fimBalao.hidden ? 'false' : 'true' );
			} );
			calcularFim( false );
		}

		// Parcelas: o "Repete?" dá lugar ao intervalo (dia, semana, mês, ano ou personalizado) e mostra a última parcela.
		function somarData( s, k, unid ) {
			var p = s.split( '-' );
			var y = +p[ 0 ], m = +p[ 1 ] - 1, d = +p[ 2 ];
			if ( unid === 'dia' || unid === 'semana' ) {
				return new Date( Date.UTC( y, m, d + ( unid === 'semana' ? 7 * k : k ) ) );
			}
			var t = y * 12 + m + ( unid === 'ano' ? 12 * k : k );
			var yy = Math.floor( t / 12 ), mm = t % 12;
			return new Date( Date.UTC( yy, mm, Math.min( d, new Date( Date.UTC( yy, mm + 1, 0 ) ).getUTCDate() ) ) );
		}
		function fmtData( dt ) {
			return ( '0' + dt.getUTCDate() ).slice( -2 ) + '/' + ( '0' + ( dt.getUTCMonth() + 1 ) ).slice( -2 ) + '/' + dt.getUTCFullYear();
		}
		function verIntervalo() {
			var box = form.querySelector( '.cok-intervalo' );
			if ( ! box || ! parcelado ) {
				return;
			}
			var n = parseInt( parcelado.querySelector( 'input[name="parcelas"]' ).value, 10 ) || 1;
			var op = meios ? meios.options[ meios.selectedIndex ] : null;
			var cartao = !! ( op && op.getAttribute( 'data-tipo' ) === 'cartao' );
			var tudo = form.querySelector( '.cok-repete-tudo' );
			if ( tudo ) {
				tudo.hidden = n > 1;
				if ( n > 1 ) {
					var fr = form.querySelector( 'select[name="frequencia"]' );
					if ( fr ) {
						fr.value = '';
					}
					var sr = form.querySelector( '.cok-so-repete' );
					if ( sr ) {
						sr.hidden = true;
					}
				}
			}
			box.hidden = n < 2 || cartao;
			var sel = box.querySelector( 'select[name="intervalo"]' );
			box.querySelector( '.cok-intervalo-custom' ).hidden = sel.value !== 'custom';
			var res = box.querySelector( '.cok-ultima-parc' );
			var data = form.querySelector( 'input[name="data"]' );
			res.textContent = '';
			if ( box.hidden || ! data || ! /^\d{4}-\d{2}-\d{2}$/.test( data.value ) ) {
				return;
			}
			var qtd = 1, unid = sel.value;
			if ( sel.value === 'custom' ) {
				qtd = Math.max( 1, parseInt( box.querySelector( 'input[name="intervalo_qtd"]' ).value, 10 ) || 1 );
				unid = box.querySelector( 'select[name="intervalo_unid"]' ).value;
			}
			res.textContent = n + ' parcelas: de ' + fmtData( somarData( data.value, 0, 'dia' ) ) + ' a ' + fmtData( somarData( data.value, ( n - 1 ) * qtd, unid ) ) + '.';
		}
		if ( form.querySelector( '.cok-intervalo' ) ) {
			[ 'select[name="intervalo"]', 'input[name="intervalo_qtd"]', 'select[name="intervalo_unid"]', 'input[name="data"]' ].forEach( function ( q ) {
				var el = form.querySelector( q );
				if ( el ) {
					el.addEventListener( 'change', verIntervalo );
					el.addEventListener( 'input', verIntervalo );
				}
			} );
		}

		// Aviso de data antiga (conta que repete só é criada a partir de 3 meses atrás).
		var avisoAntigo = form.querySelector( '.cok-aviso-antigo' );
		if ( avisoAntigo ) {
			var verAntigo = function () {
				var ini = inicioDoForm();
				var hoje = new Date();
				var agora = hoje.getFullYear() * 12 + hoje.getMonth();
				var f = form.querySelector( 'select[name="frequencia"]' );
				var repete = !! form.querySelector( 'input[name="inicio"]' ) || !! ( f && f.value );
				if ( ini === null || ini >= agora - 3 ) {
					avisoAntigo.hidden = true;
					return;
				}
				var atras = agora - ini;
				var texto = '⚠️ Essa data é de ' + nomeMes( ini ) + ', ' + atras + ( atras === 1 ? ' mês' : ' meses' ) + ' atrás. ';
				if ( repete ) {
					texto += 'Conta que repete só é criada a partir de ' + nomeMes( agora - 3 ) + ': os meses antes disso não aparecem. Se a 1ª parcela já passou, use a data da próxima e digite em “Até” o mês da última.';
				} else {
					texto += 'Confira se é isso mesmo.';
				}
				avisoAntigo.textContent = texto;
				avisoAntigo.hidden = false;
			};
			[ 'input[name="data"]', 'input[name="inicio"]', 'select[name="frequencia"]' ].forEach( function ( q ) {
				var el = form.querySelector( q );
				if ( el ) {
					el.addEventListener( 'change', verAntigo );
					el.addEventListener( 'input', verAntigo );
				}
			} );
			verAntigo();
		}

		// Fixa: valor em reais ou % das entradas do mês (dízimo). Entrada é sempre em reais.
		function verModo() {
			var escolhido = form.querySelector( 'input[name="modo"]:checked' );
			if ( ! escolhido ) {
				return;
			}
			var tipo = form.querySelector( 'input[name="tipo"]:checked' );
			var pct = escolhido.value === 'percentual' && ! ( tipo && tipo.value === 'entrada' );
			form.querySelectorAll( '.cok-so-pct' ).forEach( function ( el ) {
				el.hidden = ! pct;
			} );
			form.querySelectorAll( '.cok-so-fixo' ).forEach( function ( el ) {
				el.hidden = pct;
			} );
			var v = form.querySelector( 'input[name="valor"]' );
			var p = form.querySelector( 'input[name="percentual"]' );
			if ( v ) {
				v.required = ! pct;
			}
			if ( p ) {
				p.required = pct;
			}
		}
		form.querySelectorAll( 'input[name="modo"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', verModo );
		} );

		form.querySelectorAll( 'input[name="tipo"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				verTipo();
				filtrarGrupos();
				verCad();
				verModo();
			} );
		} );
		if ( meios ) {
			meios.addEventListener( 'change', verCartao );
		}
		filtrarGrupos();
		verCartao();
		verCad();
		verTipo();
		verModo();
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

/*
 * Sugestão de grupo e "de quem é" enquanto a pessoa digita a descrição.
 * Ordem: 1) o que a carteira já lançou com essa descrição; 2) nome de pessoa/empresa cadastrada
 * na descrição ("Salário Pami" -> Pamila); 3) palavras comuns (luz -> Energia, posto -> Combustível).
 * Nunca troca o que a pessoa escolheu com a mão.
 */
( function () {
	'use strict';

	function norm( s ) {
		return ( s || '' ).normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, ' ' ).trim();
	}

	// palavra(s) na descrição -> início do nome do subgrupo padrão
	var PALAVRAS = [
		[ 'salario|holerite|contracheque', 'salario', 'entrada' ],
		[ 'pro labore|prolabore|retirada', 'pro labore', 'entrada' ],
		[ '13|decimo terceiro|ferias', '13', 'entrada' ],
		[ 'aluguel recebido|alugueis|inquilino', 'alugueis recebidos', 'entrada' ],
		[ 'venda|vendas|servico|servicos|cliente', 'vendas', 'entrada' ],
		[ 'rendimento|rendimentos|dividendos', 'rendimentos', 'entrada' ],
		[ 'reembolso', 'reembolsos', 'entrada' ],
		[ 'aluguel|prestacao da casa', 'prestacao ou aluguel', 'saida' ],
		[ 'condominio', 'condominio', 'saida' ],
		[ 'iptu', 'iptu', 'saida' ],
		[ 'energia|luz|coelba|neoenergia|enel|cemig|light|copel|celpe|cosern', 'energia', 'saida' ],
		[ 'agua|embasa|sabesp|cedae|compesa|copasa', 'agua', 'saida' ],
		[ 'internet|wifi|fibra|banda larga', 'internet', 'saida' ],
		[ 'gas|botijao', 'gas', 'saida' ],
		[ 'mercado|supermercado|atacadao|assai|atakarejo|carrefour|gbarbosa|pao de acucar', 'supermercado', 'saida' ],
		[ 'feira|hortifruti|sacolao', 'feira', 'saida' ],
		[ 'padaria', 'padaria', 'saida' ],
		[ 'restaurante|ifood|delivery|lanche|pizza|pizzaria|hamburguer', 'restaurante', 'saida' ],
		[ 'posto|gasolina|combustivel|etanol|alcool|diesel|shell|ipiranga', 'combustivel', 'saida' ],
		[ 'ipva|licenciamento|detran', 'ipva', 'saida' ],
		[ 'oficina|revisao|pecas|pneu|pneus|mecanico', 'revisao', 'saida' ],
		[ 'estacionamento|pedagio|sem parar|veloe|conectcar', 'estacionamento', 'saida' ],
		[ 'diarista|faxina|faxineira', 'diarista', 'saida' ],
		[ 'celular|claro|tim|vivo|recarga', 'celular', 'saida' ],
		[ 'netflix|spotify|streaming|amazon prime|disney|youtube|globoplay|assinatura|claude|chatgpt|icloud', 'assinaturas', 'saida' ],
		[ 'plano de saude|unimed|hapvida|amil|sulamerica', 'plano de saude', 'saida' ],
		[ 'farmacia|drogaria|pague menos|drogasil|raia', 'farmacia', 'saida' ],
		[ 'consulta|exame|medico|dentista|laboratorio|clinica', 'consultas', 'saida' ],
		[ 'academia|smartfit|smart fit', 'academia', 'saida' ],
		[ 'escola|faculdade|mensalidade escolar|colegio', 'escola', 'saida' ],
		[ 'curso|cursos|ingles|idioma', 'cursos', 'saida' ],
		[ 'mesada', 'mesada', 'saida' ],
		[ 'presente|presentes', 'presentes', 'saida' ],
		[ 'emprestimo|consignado', 'emprestimos', 'saida' ],
		[ 'financiamento', 'financiamentos', 'saida' ],
		[ 'tarifa|juros|anuidade|iof', 'tarifas', 'saida' ],
		[ 'pedreiro|mao de obra', 'mao de obra', 'saida' ],
		[ 'material de construcao', 'material', 'saida' ],
		[ 'imposto de renda|irpf', 'imposto de renda', 'saida' ],
		[ 'das mei|das simples|simples nacional|mei', 'das', 'saida' ],
		[ 'viagem|hotel|passagem|airbnb|pousada', 'viagens', 'saida' ],
		[ 'cinema|passeio', 'passeios', 'saida' ],
		[ 'dizimo|oferta|doacao', 'dizimo', 'saida' ],
		[ 'aplicacao|cdb|tesouro direto|poupanca', 'aplicacoes', 'investimento' ],
		[ 'previdencia', 'previdencia', 'investimento' ],
		[ 'reserva de emergencia', 'reserva', 'investimento' ]
	];

	var el = document.getElementById( 'cok-dicas' );
	var historico = [];
	try {
		historico = el ? JSON.parse( el.textContent ) : [];
	} catch ( e ) {
		historico = [];
	}
	historico = historico.map( function ( h ) {
		return { d: norm( h[ 0 ] ), tipo: h[ 1 ], grupo: h[ 2 ], titular: h[ 3 ] };
	} );

	function tem( texto, palavras ) {
		var t = ' ' + texto + ' ';
		return palavras.some( function ( p ) {
			return p && t.indexOf( ' ' + p + ' ' ) >= 0;
		} );
	}

	function parecido( a, b ) {
		// mesma palavra com 1 letra diferente (pamy/pami)
		if ( a.length < 4 || Math.abs( a.length - b.length ) > 1 ) {
			return false;
		}
		var i = 0, j = 0, dif = 0;
		while ( i < a.length && j < b.length ) {
			if ( a[ i ] === b[ j ] ) {
				i++; j++;
				continue;
			}
			if ( ++dif > 1 ) {
				return false;
			}
			if ( a.length > b.length ) {
				i++;
			} else if ( b.length > a.length ) {
				j++;
			} else {
				i++; j++;
			}
		}
		return dif + ( a.length - i ) + ( b.length - j ) <= 1;
	}

	function pessoaNaDescricao( desc, select, semEmpresa ) {
		var palavras = desc.split( ' ' ).filter( function ( w ) {
			return w.length >= 3;
		} );
		var melhor = null, nota = 0;
		Array.prototype.forEach.call( select.options, function ( op ) {
			if ( semEmpresa && /\(empresa\)/.test( op.text ) ) {
				return;
			}
			norm( op.text.replace( /\(empresa\)/, '' ) ).split( ' ' ).forEach( function ( n ) {
				if ( n.length < 3 ) {
					return;
				}
				palavras.forEach( function ( w ) {
					var p = 0;
					if ( w === n ) {
						p = 3;
					} else if ( w.length >= 3 && n.indexOf( w ) === 0 ) {
						p = 2; // "pami" -> "pamila"
					} else if ( parecido( w, n ) ) {
						p = 1;
					} else if ( w.length >= 4 && n.length >= 4 && w.slice( 0, 3 ) === n.slice( 0, 3 ) ) {
						p = 0.5; // apelido: "pamy" -> "pamila"
					}
					if ( p > nota ) {
						nota = p;
						melhor = op.value;
					}
				} );
			} );
		} );
		return melhor;
	}

	function doHistorico( desc ) {
		var achado = null, tam = 0;
		historico.forEach( function ( h ) {
			if ( ! h.d ) {
				return;
			}
			if ( h.d === desc ) {
				if ( tam < 999 ) {
					achado = h;
					tam = 999;
				}
				return;
			}
			if ( desc.length >= 5 && h.d.length >= 4 && ( desc.indexOf( h.d + ' ' ) === 0 || h.d.indexOf( desc + ' ' ) === 0 ) ) {
				var t = Math.min( h.d.length, desc.length );
				if ( t > tam ) {
					achado = h;
					tam = t;
				}
			}
		} );
		return achado;
	}

	function grupoPorPalavra( desc, select ) {
		var achado = null;
		PALAVRAS.some( function ( p ) {
			if ( ! tem( desc, p[ 0 ].split( '|' ) ) ) {
				return false;
			}
			var og = select.querySelectorAll( 'optgroup[data-tipo="' + p[ 2 ] + '"] option' );
			for ( var i = 0; i < og.length; i++ ) {
				if ( norm( og[ i ].text ).indexOf( p[ 1 ] ) === 0 ) {
					achado = { grupo: og[ i ].value, tipo: p[ 2 ] };
					return true;
				}
			}
			return false;
		} );
		if ( achado ) {
			return achado;
		}
		// nome do próprio subgrupo escrito na descrição (inclusive grupos que a pessoa criou)
		var ops = select.querySelectorAll( 'optgroup option' );
		for ( var i = 0; i < ops.length; i++ ) {
			var nome = norm( ops[ i ].text );
			if ( nome.length >= 4 && tem( desc, [ nome ] ) ) {
				return { grupo: ops[ i ].value, tipo: ops[ i ].parentNode.getAttribute( 'data-tipo' ) };
			}
		}
		return null;
	}

	function marcar( campo ) {
		campo.classList.remove( 'cok-sugerido' );
		void campo.offsetWidth;
		campo.classList.add( 'cok-sugerido' );
	}

	document.querySelectorAll( 'form.cok-form' ).forEach( function ( form ) {
		var desc = form.querySelector( 'input[name="descricao"]' );
		var grupo = form.querySelector( 'select.cok-grupos' );
		var titular = form.querySelector( 'select[name="titular_id"]' );
		if ( ! desc || ( ! grupo && ! titular ) ) {
			return;
		}
		// O que a pessoa mexeu com a mão não é trocado. Na edição, o que já veio preenchido conta como escolhido.
		var mao = { grupo: !! ( grupo && grupo.value ), tipo: !! form.querySelector( 'input[name="id"]' ), titular: false };
		if ( grupo ) {
			grupo.addEventListener( 'change', function () {
				mao.grupo = true;
			} );
		}
		if ( titular ) {
			titular.addEventListener( 'change', function () {
				mao.titular = true;
			} );
		}
		form.querySelectorAll( 'input[name="tipo"]' ).forEach( function ( r ) {
			r.addEventListener( 'click', function ( ev ) {
				if ( ev.isTrusted ) {
					mao.tipo = true;
				}
			} );
		} );

		var espera;
		desc.addEventListener( 'input', function () {
			clearTimeout( espera );
			espera = setTimeout( sugerir, 250 );
		} );

		function sugerir() {
			var d = norm( desc.value );
			if ( d.length < 3 ) {
				return;
			}
			var h = doHistorico( d );
			var g = h && h.grupo ? { grupo: String( h.grupo ), tipo: h.tipo } : ( grupo ? grupoPorPalavra( d, grupo ) : null );

			if ( g && grupo && ! mao.grupo ) {
				var radio = form.querySelector( 'input[name="tipo"][value="' + g.tipo + '"]' );
				var atual = form.querySelector( 'input[name="tipo"]:checked' );
				if ( radio && atual && atual.value !== g.tipo && ! mao.tipo ) {
					radio.click(); // troca para entrada/saída e refaz a lista de grupos
				}
				var cabe = grupo.querySelector( 'option[value="' + g.grupo + '"]' );
				if ( cabe && ! cabe.parentNode.disabled && grupo.value !== g.grupo ) {
					grupo.value = g.grupo;
					marcar( grupo );
				}
			}
			if ( titular && ! mao.titular ) {
				// Salário e pró-labore são da pessoa que recebe, mesmo com o nome da empresa na descrição.
				var p = pessoaNaDescricao( d, titular, tem( d, [ 'salario', 'pro labore', 'prolabore', 'retirada' ] ) ) || ( h && h.titular ? String( h.titular ) : null );
				if ( p && titular.querySelector( 'option[value="' + p + '"]' ) && titular.value !== p ) {
					titular.value = p;
					marcar( titular );
				}
			}
		}
	} );
} )();

/*
 * Campos só com o que cabe neles: valor/saldo = números, vírgula, ponto e "-" no começo;
 * dia, parcelas e final do cartão = só números; WhatsApp = números, ( ) + - e espaço;
 * nome de pessoa = letras (empresa pode ter números). Colar "R$ 1.234,56" vira "1.234,56".
 */
( function () {
	'use strict';
	function regra( c ) {
		if ( c.inputMode === 'decimal' ) {
			return function ( v ) {
				var neg = /^\s*-/.test( v );
				return ( neg ? '-' : '' ) + v.replace( /[^\d.,]/g, '' );
			};
		}
		if ( c.inputMode === 'numeric' ) {
			return function ( v ) {
				return v.replace( /\D/g, '' );
			};
		}
		if ( c.inputMode === 'tel' ) {
			return function ( v ) {
				return v.replace( /[^\d()+\s-]/g, '' );
			};
		}
		if ( c.getAttribute( 'data-so' ) === 'nome' ) {
			var tipo = c.form && c.form.querySelector( 'select[name="tipo"]' );
			if ( ! tipo || tipo.value === 'pessoa' ) {
				return function ( v ) {
					return v.replace( /[^A-Za-zÀ-ÖØ-öø-ÿ\s'.-]/g, '' ).replace( /\s{2,}/g, ' ' );
				};
			}
		}
		return null;
	}
	document.addEventListener( 'input', function ( ev ) {
		var c = ev.target;
		if ( ! c || c.tagName !== 'INPUT' || c.type !== 'text' ) {
			return;
		}
		var f = regra( c );
		if ( ! f ) {
			return;
		}
		var antes = c.value;
		var novo = f( antes );
		if ( novo !== antes ) {
			var pos = ( c.selectionStart || 0 ) - ( antes.length - novo.length );
			c.value = novo;
			try {
				c.setSelectionRange( Math.max( 0, pos ), Math.max( 0, pos ) );
			} catch ( e ) {}
		}
	} );
	// Antes de entrar: digitado ou colado, só passa o que cabe (e o limite de letras vale para o já limpo).
	document.addEventListener( 'beforeinput', function ( ev ) {
		var c = ev.target;
		if ( ! c || c.tagName !== 'INPUT' || ev.data === null || ev.data === undefined ) {
			return;
		}
		if ( c.type === 'number' ) {
			// dia, parcelas: o navegador aceitaria "e", "+", "-", "," e "."
			if ( /\D/.test( ev.data ) ) {
				ev.preventDefault();
				var so = ev.data.replace( /\D/g, '' );
				if ( so ) {
					c.value = c.value + so; // campo de número não tem cursor: completa no fim
					c.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				}
			}
			return;
		}
		if ( c.type !== 'text' ) {
			return;
		}
		var f = regra( c );
		if ( ! f ) {
			return;
		}
		var ini = c.selectionStart || 0;
		var fim = c.selectionEnd || 0;
		var bruto = c.value.slice( 0, ini ) + ev.data + c.value.slice( fim );
		var limpo = f( bruto );
		var cabe = c.maxLength > 0 ? limpo.slice( 0, c.maxLength ) : limpo;
		if ( cabe === bruto ) {
			return; // nada a limpar
		}
		ev.preventDefault();
		var pos = Math.min( cabe.length, ini + f( ev.data ).length );
		c.value = cabe;
		try {
			c.setSelectionRange( pos, pos );
		} catch ( e ) {}
		c.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
	// Dia, parcelas e final do cartão também abrem o teclado de números no celular.
	document.querySelectorAll( 'input[type="number"]' ).forEach( function ( c ) {
		c.setAttribute( 'inputmode', 'numeric' );
	} );
} )();

/* Fixa com valor novo: mostra "só este mês / deste mês em diante" quando o valor muda. */
( function () {
	'use strict';
	document.querySelectorAll( 'form' ).forEach( function ( form ) {
		var escolha = form.querySelector( '.cok-alcance' );
		var valor = form.querySelector( 'input[name="valor"]' );
		if ( ! escolha || ! valor ) {
			return;
		}
		// Editar: mostra quando algum campo marcado com data-original mudou (valor, nome, grupo, de quem é, meio).
		// "Pago ✓" do mês: o campo começa vazio, mostra quando digita um valor.
		var campos = form.querySelectorAll( '[data-original]' );
		// Ponto de partida = o que a tela mostrou ao abrir (um select sem escolha pode vir com a 1ª opção marcada).
		campos.forEach( function ( c ) {
			c.setAttribute( 'data-original', c.value.trim() );
		} );
		function ver() {
			if ( ! campos.length ) {
				escolha.hidden = valor.value.trim() === '';
				return;
			}
			var mudou = false;
			campos.forEach( function ( c ) {
				if ( c.value.trim() !== ( c.getAttribute( 'data-original' ) || '' ) ) {
					mudou = true;
				}
			} );
			escolha.hidden = ! mudou;
		}
		form.addEventListener( 'input', ver );
		form.addEventListener( 'change', ver );
		ver();
	} );
} )();

/* Aba Ano: tocar num valor abre a lista do que está nele, para mudar o valor ou apagar. */
( function () {
	'use strict';
	var janela = document.getElementById( 'cok-janela-ano' );
	var fonte = document.getElementById( 'cok-ano-itens' );
	if ( ! janela || ! fonte ) {
		return;
	}
	var itens = {};
	try {
		itens = JSON.parse( fonte.textContent ) || {};
	} catch ( e ) {}
	var corpo = janela.querySelector( '.cok-janela-corpo' );
	var titulo = janela.querySelector( '.cok-janela-titulo' );

	function el( tag, attrs, texto ) {
		var e = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			e.setAttribute( k, attrs[ k ] );
		} );
		if ( texto ) {
			e.textContent = texto;
		}
		return e;
	}
	function formulario( faz, id ) {
		var f = el( 'form', { method: 'post', action: janela.getAttribute( 'data-acao' ), 'class': 'cok-inline' } );
		f.appendChild( el( 'input', { type: 'hidden', name: 'action', value: 'carteiraok_acao' } ) );
		f.appendChild( el( 'input', { type: 'hidden', name: 'faz', value: faz } ) );
		f.appendChild( el( 'input', { type: 'hidden', name: '_cok', value: janela.getAttribute( 'data-n-' + faz ) } ) );
		f.appendChild( el( 'input', { type: 'hidden', name: 'id', value: String( id ) } ) );
		f.appendChild( el( 'input', { type: 'hidden', name: 'volta_ano', value: janela.getAttribute( 'data-ano' ) } ) );
		return f;
	}
	function linha( l ) {
		var li = el( 'li', { 'class': 'cok-janela-item' + ( l.p ? ' cok-previsto' : '' ) } );
		var topo = el( 'div', { 'class': 'cok-janela-desc' } );
		topo.appendChild( el( 'strong', {}, l.d ) );
		var det = [ l.dt ];
		if ( l.pc ) {
			det.push( 'parcela ' + l.pc );
		}
		if ( l.p ) {
			det.push( 'previsto' );
		}
		if ( l.pct ) {
			det.push( l.pct + '% das entradas' );
		}
		topo.appendChild( el( 'small', {}, det.join( ' · ' ) ) );
		li.appendChild( topo );

		var fv = formulario( 'valor', l.id );
		fv.classList.add( 'cok-janela-valor' );
		var campo = el( 'input', { type: 'text', name: 'valor', inputmode: 'decimal', value: l.v, 'aria-label': 'Valor de ' + l.d, required: 'required' } );
		fv.appendChild( campo );
		var alc = null;
		if ( l.fx ) {
			alc = el( 'span', { 'class': 'cok-alcance-mini' } );
			alc.hidden = true;
			[ [ 'este', 'só este mês' ], [ 'diante', 'daqui pra frente' ] ].forEach( function ( o, i ) {
				var lb = el( 'label' );
				var r = el( 'input', { type: 'radio', name: 'alcance', value: o[ 0 ] } );
				r.checked = i === 0;
				lb.appendChild( r );
				lb.appendChild( document.createTextNode( ' ' + o[ 1 ] ) );
				alc.appendChild( lb );
			} );
		}
		var salvar = el( 'button', { 'class': 'cok-mini' }, 'Salvar' );
		salvar.hidden = true;
		campo.addEventListener( 'input', function () {
			var mudou = campo.value.trim() !== '' && campo.value.trim() !== l.v;
			salvar.hidden = ! mudou;
			if ( alc ) {
				alc.hidden = ! mudou;
			}
		} );
		if ( alc ) {
			fv.appendChild( alc );
		}
		fv.appendChild( salvar );
		li.appendChild( fv );

		var acoes = el( 'div', { 'class': 'cok-janela-acoes' } );
		var fa = formulario( 'apagar', l.id );
		if ( l.cp ) {
			var lt = el( 'label', { 'class': 'cok-check-mini' } );
			lt.appendChild( el( 'input', { type: 'checkbox', name: 'todas', value: '1' } ) );
			lt.appendChild( document.createTextNode( ' todas as parcelas' ) );
			fa.appendChild( lt );
		}
		fa.appendChild( el( 'button', { 'class': 'cok-mini cok-perigo', 'data-confirma': 'Apagar ' + l.d + '?' }, 'Apagar' ) );
		acoes.appendChild( fa );
		var ed = janela.getAttribute( 'data-editar' );
		acoes.appendChild( el( 'a', { 'class': 'cok-mini', href: ed + ( ed.indexOf( '?' ) < 0 ? '?' : '&' ) + 'id=' + l.id }, 'Editar tudo' ) );
		li.appendChild( acoes );
		return li;
	}
	function abrir( td ) {
		var chave = td.getAttribute( 'data-c' );
		var partes = chave.split( '|' );
		var lista = itens[ chave ] || [];
		titulo.textContent = td.getAttribute( 'data-nome' );
		corpo.innerHTML = '';
		if ( lista.length ) {
			var ul = el( 'ul', { 'class': 'cok-janela-lista' } );
			lista.forEach( function ( l ) {
				ul.appendChild( linha( l ) );
			} );
			corpo.appendChild( ul );
		} else {
			corpo.appendChild( el( 'p', { 'class': 'cok-nota' }, 'Nada lançado aqui.' ) );
		}
		// Lançar mais neste grupo e mês (dia 1, ou hoje se for o mês atual).
		var hoje = new Date();
		var mesAtual = hoje.getFullYear() + '-' + ( hoje.getMonth() < 9 ? '0' : '' ) + ( hoje.getMonth() + 1 );
		var data = partes[ 2 ].slice( 0, 7 ) === mesAtual ? mesAtual + '-' + ( hoje.getDate() < 10 ? '0' : '' ) + hoje.getDate() : partes[ 2 ];
		var la = janela.getAttribute( 'data-lancar' );
		if ( partes[ 0 ] !== 'receber' ) {
			corpo.appendChild( el( 'a', {
				'class': 'cok-botao cok-claro cok-janela-lancar',
				href: la + ( la.indexOf( '?' ) < 0 ? '?' : '&' ) + 'tipo=' + partes[ 0 ] + '&grupo=' + ( td.getAttribute( 'data-g' ) || 0 ) + '&data=' + data
			}, '+ Lançar aqui' ) );
		}
		if ( janela.showModal ) {
			janela.showModal();
		} else {
			janela.setAttribute( 'open', '' );
		}
	}
	document.addEventListener( 'click', function ( ev ) {
		var td = ev.target.closest( 'td.cok-cel' );
		if ( td ) {
			abrir( td );
		}
	} );
	document.addEventListener( 'keydown', function ( ev ) {
		if ( ( ev.key === 'Enter' || ev.key === ' ' ) && ev.target.classList && ev.target.classList.contains( 'cok-cel' ) ) {
			ev.preventDefault();
			abrir( ev.target );
		}
	} );
	janela.querySelector( '.cok-janela-fechar' ).addEventListener( 'click', function () {
		janela.close ? janela.close() : janela.removeAttribute( 'open' );
	} );
	// Tocar fora da janela fecha.
	janela.addEventListener( 'click', function ( ev ) {
		if ( ev.target === janela && janela.close ) {
			janela.close();
		}
	} );
} )();

// Conferência: "De quem é" de uma vez (todos os itens ou os de um cartão adicional).
document.addEventListener( 'change', function ( ev ) {
	var sel = ev.target;
	if ( ! sel.classList || ! sel.classList.contains( 'cok-de-quem-todos' ) || ! sel.value ) {
		return;
	}
	var cartao = sel.getAttribute( 'data-cartao' );
	document.querySelectorAll( '.cok-conf-item' ).forEach( function ( li ) {
		if ( cartao !== '*' && li.getAttribute( 'data-cartao' ) !== cartao ) {
			return;
		}
		var s = li.querySelector( 'select[name$="[titular_id]"]' );
		if ( s ) {
			s.value = sel.value;
			s.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );
} );

// "De quem é" com pessoa marcada "recebo de volta" em Cadastros: marca (ou desmarca) o "vou receber de volta" ao lado.
document.addEventListener( 'change', function ( ev ) {
	var s = ev.target;
	if ( ! s.matches || ! s.matches( 'select[name="titular_id"], select[name$="[titular_id]"]' ) ) {
		return;
	}
	var caixa = s.closest( '.cok-conf-item, form' );
	var r     = caixa && caixa.querySelector( 'input[type=checkbox][name="reembolsavel"], input[type=checkbox][name$="[reembolsavel]"]' );
	var op    = s.options[ s.selectedIndex ];
	var tipo  = caixa && caixa.getAttribute( 'data-tipo' );
	if ( r && op ) {
		r.checked = op.getAttribute( 'data-reembolsa' ) === '1' && ( ! tipo || tipo === 'saida' );
	}
} );

// Conferência com o PDF: soma só os marcados (e os já lançados antes) e mostra a diferença para o total da fatura, na hora.
( function () {
	var caixas = document.querySelectorAll( '.cok-conferencia' );
	if ( ! caixas.length ) {
		return;
	}
	function centavos( txt ) {
		var t = String( txt || '' ).replace( /[^0-9,.-]/g, '' );
		if ( t.indexOf( ',' ) >= 0 ) {
			t = t.replace( /\./g, '' ).replace( ',', '.' );
		}
		var v = Math.round( Math.abs( parseFloat( t ) || 0 ) * 100 );
		return v;
	}
	function moeda( c ) {
		var neg = c < 0;
		c = Math.abs( c );
		var reais = Math.floor( c / 100 ).toString().replace( /\B(?=(\d{3})+(?!\d))/g, '.' );
		return ( neg ? '-' : '' ) + 'R$ ' + reais + ',' + String( c % 100 ).padStart( 2, '0' );
	}
	function somar() {
		var marcados = 0;
		var ja = 0;
		document.querySelectorAll( '.cok-conf-item' ).forEach( function ( li ) {
			var sinal = parseInt( li.getAttribute( 'data-sinal' ), 10 ) || 0;
			// Comprovante de compra parcelada: o total é a compra inteira (esta parcela e as próximas, se forem lançadas).
			var fut   = li.querySelector( 'input[name$="[futuras]"]' );
			var mult  = fut && ! fut.checked ? 1 : ( parseInt( li.getAttribute( 'data-mult' ), 10 ) || 1 );
			var cx    = li.querySelector( '.cok-conf-incluir input' );
			var valor = li.querySelector( '.cok-conf-valor' );
			var v     = sinal * centavos( valor && valor.value ) * mult;
			if ( cx && cx.checked ) {
				marcados += v;
			} else if ( li.getAttribute( 'data-ja' ) === '1' ) {
				ja += v;
			}
		} );
		caixas.forEach( function ( cx ) {
			var total = parseInt( cx.getAttribute( 'data-total' ), 10 ) || 0;
			var dif   = total - marcados - ja;
			var ok    = Math.abs( dif ) <= ( parseInt( cx.getAttribute( 'data-tol' ), 10 ) || 1 );
			var put   = function ( k, t ) {
				var el = cx.querySelector( '[data-soma="' + k + '"]' );
				if ( el ) {
					el.textContent = t;
				}
			};
			put( 'marcados', moeda( marcados ) );
			put( 'ja', moeda( ja ) );
			var jaEl = cx.querySelector( '[data-soma="ja"]' );
			if ( jaEl ) {
				jaEl.parentNode.hidden = ! ja;
			}
			if ( cx.getAttribute( 'data-confere' ) === '1' ) {
				put( 'dif', moeda( dif ) );
				put( 'msg', ok ? '✓ Bateu com o total do documento.' : ( dif > 0
					? 'Faltam ' + moeda( dif ) + ' para chegar ao total: veja se ficou de fora alguma linha (ou um item desmarcado que é de verdade).'
					: 'Passou ' + moeda( -dif ) + ' do total: veja se há algum item repetido marcado.' ) );
				cx.classList.toggle( 'cok-bateu', ok );
				cx.classList.toggle( 'cok-nao-bateu', ! ok );
			}
		} );
	}
	document.addEventListener( 'change', function ( ev ) {
		if ( ev.target.closest && ev.target.closest( '.cok-conf-item' ) ) {
			somar();
		}
	} );
	document.addEventListener( 'input', function ( ev ) {
		if ( ev.target.classList && ev.target.classList.contains( 'cok-conf-valor' ) ) {
			somar();
		}
	} );
	somar();
} )();

( function () {
	'use strict';

	/*
	 * Grupos: na conferência, cada item só mostra os grupos do tipo dele (gasto ou entrada);
	 * "＋ Criar grupo novo…" abre um campinho ali mesmo e o grupo criado já fica escolhido (em todas as listas da tela).
	 */
	function tipoDoSelect( sel ) {
		var li = sel.closest( '.cok-conf-item' );
		if ( li ) {
			return li.getAttribute( 'data-tipo' ) === 'entrada' ? 'entrada' : 'saida';
		}
		var f = sel.form && sel.form.querySelector( 'input[name="tipo"]:checked' );
		return f ? f.value : 'saida';
	}
	document.querySelectorAll( '.cok-conf-item select.cok-grupos' ).forEach( function ( sel ) {
		var tipo = tipoDoSelect( sel );
		sel.querySelectorAll( 'optgroup' ).forEach( function ( og ) {
			var t = og.getAttribute( 'data-tipo' );
			var mostra = tipo === 'entrada' ? t === 'entrada' : t !== 'entrada';
			if ( ! mostra && ! og.querySelector( 'option:checked' ) ) {
				og.hidden = true;
				og.disabled = true;
			}
		} );
	} );
	document.querySelectorAll( 'select.cok-grupos' ).forEach( function ( sel ) {
		sel.setAttribute( 'data-antes', sel.value === 'novo' ? '' : sel.value );
	} );
	document.addEventListener( 'change', function ( ev ) {
		var sel = ev.target;
		if ( ! sel.matches || ! sel.matches( 'select.cok-grupos' ) ) {
			return;
		}
		if ( sel.value !== 'novo' ) {
			sel.setAttribute( 'data-antes', sel.value );
			return;
		}
		sel.value = sel.getAttribute( 'data-antes' ) || '';
		if ( ! window.CarteiraokGrupo ) {
			window.alert( 'Crie o grupo em Cadastros.' );
			return;
		}
		var ancora = sel.parentNode.tagName === 'LABEL' ? sel.parentNode : sel; // fora do <label>, para o clique não ir para a lista
		var velho = ancora.parentNode.querySelector( '.cok-grupo-novo' );
		if ( velho ) {
			velho.querySelector( 'input' ).focus();
			return;
		}
		var tipo = tipoDoSelect( sel );
		var caixa = document.createElement( 'div' );
		caixa.className = 'cok-grupo-novo';
		var nome = document.createElement( 'input' );
		nome.type = 'text';
		nome.maxLength = 80;
		nome.placeholder = tipo === 'entrada' ? 'Nome do grupo de entrada' : 'Nome do grupo (ex.: Compras online)';
		var pai = document.createElement( 'select' );
		pai.innerHTML = '<option value="">como grupo principal</option>';
		sel.querySelectorAll( 'optgroup[data-id]' ).forEach( function ( og ) {
			var t = og.getAttribute( 'data-tipo' );
			if ( tipo === 'entrada' ? t === 'entrada' : t !== 'entrada' ) {
				var o = document.createElement( 'option' );
				o.value = og.getAttribute( 'data-id' );
				o.textContent = 'dentro de ' + og.label;
				pai.appendChild( o );
			}
		} );
		var criar = document.createElement( 'button' );
		criar.type = 'button';
		criar.className = 'cok-mini cok-mini-forte';
		criar.textContent = 'Criar';
		var cancelar = document.createElement( 'button' );
		cancelar.type = 'button';
		cancelar.className = 'cok-mini';
		cancelar.textContent = 'Cancelar';
		var msg = document.createElement( 'span' );
		msg.className = 'cok-grupo-novo-msg';
		caixa.append( nome, pai, criar, cancelar, msg );
		ancora.insertAdjacentElement( 'afterend', caixa );
		nome.focus();
		cancelar.addEventListener( 'click', function () {
			caixa.remove();
		} );
		nome.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' ) {
				e.preventDefault(); // não envia o formulário inteiro
				criar.click();
			} else if ( e.key === 'Escape' ) {
				caixa.remove();
			}
		} );
		criar.addEventListener( 'click', function () {
			if ( ! nome.value.trim() ) {
				nome.focus();
				return;
			}
			criar.disabled = true;
			msg.textContent = 'Criando…';
			var dados = new FormData();
			dados.append( 'action', 'carteiraok_grupo_novo' );
			dados.append( '_cok', window.CarteiraokGrupo.nonce );
			dados.append( 'nome', nome.value.trim() );
			dados.append( 'pai_id', pai.value );
			dados.append( 'tipo', tipo === 'entrada' ? 'entrada' : 'saida' );
			fetch( window.CarteiraokGrupo.url, { method: 'POST', body: dados, credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( r ) {
					if ( ! r || ! r.success ) {
						throw new Error( r && r.data && r.data.msg ? r.data.msg : 'Não consegui criar agora.' );
					}
					var g = r.data;
					document.querySelectorAll( 'select.cok-grupos' ).forEach( function ( s ) {
						if ( s.querySelector( 'option[value="' + g.id + '"]' ) ) {
							return;
						}
						var o = document.createElement( 'option' );
						o.value = g.id;
						o.textContent = g.nome;
						var og = g.pai_id ? s.querySelector( 'optgroup[data-id="' + g.pai_id + '"]' ) : null;
						if ( ! og ) {
							og = document.createElement( 'optgroup' );
							og.label = g.nome;
							og.setAttribute( 'data-tipo', g.tipo );
							og.setAttribute( 'data-id', g.id );
							s.insertBefore( og, s.querySelector( 'option[data-novo]' ) );
						}
						og.appendChild( o );
					} );
					sel.value = String( g.id );
					sel.setAttribute( 'data-antes', sel.value );
					sel.dispatchEvent( new Event( 'change', { bubbles: true } ) );
					caixa.remove();
				} )
				.catch( function ( e ) {
					criar.disabled = false;
					msg.textContent = e.message;
				} );
		} );
	} );

	/* ---------- 0.35.0: jeito de app ---------- */

	// Service worker: só guarda CSS, JS e imagens (nada de página nem de dinheiro).
	var sw = document.querySelector( 'meta[name="cok-sw"]' );
	if ( sw && 'serviceWorker' in navigator ) {
		window.addEventListener( 'load', function () {
			navigator.serviceWorker.register( sw.getAttribute( 'content' ), { scope: '/' } ).catch( function () {} );
		} );
	}

	// Abertura com o "C": some assim que a tela carrega.
	function tirarAbertura() {
		var a = document.querySelector( '.cok-abertura' );
		if ( ! a || document.documentElement.className.indexOf( 'cok-com-abertura' ) < 0 ) {
			return;
		}
		setTimeout( function () {
			a.classList.add( 'cok-sumindo' );
			setTimeout( function () {
				document.documentElement.classList.remove( 'cok-com-abertura' );
			}, 380 );
		}, 350 );
	}
	if ( 'complete' === document.readyState ) {
		tirarAbertura();
	} else {
		window.addEventListener( 'load', tirarAbertura );
	}

	// Olhinho do topo: oculta ou mostra todos os valores (.cok-val), lembrando a escolha no aparelho.
	var olho = document.querySelector( '.cok-olho' );
	if ( olho ) {
		var sincronizarOlho = function () {
			var off = document.documentElement.classList.contains( 'cok-oculto' );
			olho.setAttribute( 'aria-pressed', off ? 'true' : 'false' );
			olho.setAttribute( 'aria-label', off ? 'Mostrar valores' : 'Ocultar valores' );
		};
		sincronizarOlho();
		olho.addEventListener( 'click', function () {
			var off = document.documentElement.classList.toggle( 'cok-oculto' );
			try {
				localStorage.setItem( 'cokOculto', off ? '1' : '0' );
			} catch ( e ) {}
			sincronizarOlho();
		} );
	}

	// "Mais" do menu de baixo: fecha ao tocar fora, no fundo escuro ou com Esc.
	var mais = document.querySelector( '.cok-baixo-mais' );
	if ( mais ) {
		document.addEventListener( 'click', function ( ev ) {
			if ( mais.open && ! ev.target.closest( '.cok-folha' ) && ! ev.target.closest( '.cok-baixo-mais > summary' ) ) {
				mais.open = false;
			}
		} );
		document.addEventListener( 'keydown', function ( ev ) {
			if ( 'Escape' === ev.key && mais.open ) {
				mais.open = false;
				mais.querySelector( 'summary' ).focus();
			}
		} );
	}

	// Dica para pôr o app na tela de início (uma vez; "×" esconde de vez).
	var painel = document.querySelector( '.cok-painel' );
	var instalado = ( window.matchMedia && window.matchMedia( '(display-mode: standalone)' ).matches ) || window.navigator.standalone;
	function jaFechou() {
		try {
			return !! localStorage.getItem( 'cokDicaApp' );
		} catch ( e ) {
			return true;
		}
	}
	function mostrarDica( html, aoInstalar ) {
		if ( ! painel || instalado || jaFechou() || painel.querySelector( '.cok-instalar' ) ) {
			return;
		}
		var icone = document.querySelector( '.cok-abertura img' );
		var d = document.createElement( 'div' );
		d.className = 'cok-instalar';
		d.setAttribute( 'role', 'note' );
		d.innerHTML = ( icone ? '<img src="' + icone.getAttribute( 'src' ) + '" width="40" height="40" alt="">' : '' ) + '<p>' + html + '</p><button type="button" class="cok-instalar-fechar" aria-label="Fechar dica">×</button>';
		d.querySelector( '.cok-instalar-fechar' ).addEventListener( 'click', function () {
			try {
				localStorage.setItem( 'cokDicaApp', '1' );
			} catch ( e ) {}
			d.remove();
		} );
		if ( aoInstalar ) {
			d.querySelector( '[data-instalar]' ).addEventListener( 'click', aoInstalar );
		}
		var topo = painel.querySelector( '.cok-topo' );
		painel.insertBefore( d, topo ? topo.nextSibling : painel.firstChild );
		return d;
	}
	var ua = window.navigator.userAgent || '';
	var ios = /iPhone|iPad|iPod/.test( ua ) || ( /Macintosh/.test( ua ) && window.navigator.maxTouchPoints > 1 );
	if ( ios ) {
		mostrarDica( '<strong>Use como app:</strong> no Safari, toque em Compartilhar <svg class="cok-ios-compartilhar" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7.5 7.5 12 3l4.5 4.5M5 11v8.5A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V11"/></svg> e depois em <strong>Adicionar à Tela de Início</strong>.' );
	}
	window.addEventListener( 'beforeinstallprompt', function ( ev ) {
		ev.preventDefault();
		var pedido = ev;
		var d = mostrarDica( '<strong>Use como app:</strong> fica na tela inicial e abre sem a barra do navegador. <button type="button" class="cok-mini cok-mini-forte" data-instalar>Instalar app</button>', function () {
			pedido.prompt();
			pedido.userChoice.then( function () {
				if ( d ) {
					d.remove();
				}
			} );
		} );
	} );

	/* ---------- 0.36.0: folha de ações do Mês e salvar sem recarregar ---------- */

	function aviso( texto, erro ) {
		var t = document.querySelector( '.cok-toast' );
		if ( t ) {
			t.remove();
		}
		t = document.createElement( 'div' );
		t.className = 'cok-toast' + ( erro ? ' cok-toast-erro' : '' );
		t.setAttribute( 'role', 'status' );
		t.textContent = texto;
		document.body.appendChild( t );
		setTimeout( function () {
			t.remove();
		}, erro ? 5000 : 2600 );
	}

	function folha() {
		return document.querySelector( '.cok-folha-lanc' );
	}

	// Abre a folha de um lançamento. modo: tudo (toque), pagar ou apagar (botões do arrastar).
	function abrirFolha( li, modo ) {
		var f = folha();
		var d;
		if ( ! f || 'function' !== typeof f.showModal ) {
			return false;
		}
		try {
			d = JSON.parse( li.getAttribute( 'data-lanc' ) );
		} catch ( e ) {
			return false;
		}
		if ( 'pagar' === modo && ! d.pagar ) {
			modo = 'tudo';
		}
		f.setAttribute( 'data-modo', modo );
		f.setAttribute( 'data-pode-pagar', d.pagar ? '1' : '' );
		f.querySelector( '#cok-fl-titulo' ).textContent = d.desc;
		f.querySelector( '.cok-fl-det' ).textContent = d.det;
		f.querySelector( '.cok-fl-valor' ).textContent = ( 'entrada' === d.tipo ? '+ ' : '' ) + d.valor;
		f.querySelectorAll( 'input[name="id"]' ).forEach( function ( i ) {
			i.value = d.id;
		} );
		var pagar = f.querySelector( '.cok-fl-pagar' );
		pagar.querySelector( 'legend' ).textContent = 'entrada' === d.tipo ? 'Recebeu em qual conta?' : 'Pagou por onde?';
		pagar.querySelector( '.cok-fl-bt-pagar' ).textContent = 'entrada' === d.tipo ? 'Confirmar recebimento' : 'Confirmar pagamento';
		pagar.querySelector( 'input[name="valor"]' ).value = '';
		f.querySelector( '.cok-fl-ir-pagar' ).firstChild.textContent = 'entrada' === d.tipo ? 'Recebi' : 'Pagar';
		var marcado = pagar.querySelector( 'input[name="meio_id"][value="' + ( d.meio || 0 ) + '"]' ) || pagar.querySelector( 'input[name="meio_id"][value="0"]' );
		marcado.checked = true;
		var alc = pagar.querySelector( '.cok-fl-alcance' );
		alc.hidden = true;
		alc.setAttribute( 'data-pode', d.alcance ? '1' : '' );
		alc.querySelector( 'input[value="este"]' ).checked = true;
		f.querySelector( '.cok-fl-editar' ).setAttribute( 'href', d.editar );
		var todas = f.querySelector( '.cok-fl-todas' );
		todas.hidden = ! d.parcelas;
		todas.querySelector( 'input' ).checked = false;
		todas.querySelector( 'span' ).textContent = d.parcelas || '';
		fecharArrastos();
		f.showModal();
		return true;
	}

	// Toque numa linha: folha completa (sem JS, a linha abre o Editar). Botões do arrastar: direto em Pagar ou Apagar.
	document.addEventListener( 'click', function ( ev ) {
		var sw = ev.target.closest( '.cok-sw' );
		var a = ev.target.closest( '.cok-linha-a' );
		if ( sw ) {
			ev.preventDefault();
			abrirFolha( sw.closest( '[data-lanc]' ), sw.getAttribute( 'data-modo' ) );
			return;
		}
		if ( ! a ) {
			return;
		}
		var li = a.closest( '[data-lanc]' );
		if ( li.classList.contains( 'cok-aberta' ) || li.getAttribute( 'data-arrastou' ) ) {
			ev.preventDefault(); // toque numa linha aberta (ou fim de um arrasto) só fecha
			li.removeAttribute( 'data-arrastou' );
			fecharArrastos();
			return;
		}
		if ( abrirFolha( li, 'tudo' ) ) {
			ev.preventDefault();
		}
	} );

	// Na folha completa, "Apagar" vira a pergunta de confirmação.
	document.addEventListener( 'click', function ( ev ) {
		if ( ev.target.closest( '.cok-fl-bt-apagar' ) ) {
			folha().setAttribute( 'data-modo', 'apagar' );
		}
		if ( ev.target.closest( '.cok-fl-ir-pagar' ) ) {
			folha().setAttribute( 'data-modo', 'pagar' );
		}
	} );

	/* Arrastar a linha: para a esquerda mostra Pagar e Apagar; para a direita (ou tocar fora) fecha. */
	function larguraAcoes( li ) {
		var ac = li.querySelector( '.cok-linha-acoes' );
		return ac ? ac.offsetWidth : 0;
	}
	function posicionar( li, x, animar ) {
		var a = li.querySelector( '.cok-linha-a' );
		a.style.transition = animar ? '' : 'none';
		a.style.transform = x ? 'translateX(' + x + 'px)' : '';
		li.classList.toggle( 'cok-aberta', x < 0 && animar );
		li.classList.add( 'cok-arrastando' ); // botões visíveis enquanto mexe e enquanto volta
		clearTimeout( li._cokVolta );
		if ( animar && ! x ) {
			li._cokVolta = setTimeout( function () {
				li.classList.remove( 'cok-arrastando' );
			}, 260 );
		}
	}
	function fecharArrastos( exceto ) {
		document.querySelectorAll( '.cok-linha.cok-aberta' ).forEach( function ( li ) {
			if ( li !== exceto ) {
				posicionar( li, 0, true );
			}
		} );
	}
	var arr = null;
	document.addEventListener( 'touchstart', function ( ev ) {
		var li = ev.target.closest( '.cok-linha' );
		if ( ! li || ev.target.closest( '.cok-sw' ) || 1 !== ev.touches.length ) {
			if ( ! ev.target.closest( '.cok-linha-acoes' ) ) {
				fecharArrastos();
			}
			arr = null;
			return;
		}
		fecharArrastos( li );
		arr = { li: li, x0: ev.touches[0].clientX, y0: ev.touches[0].clientY, base: li.classList.contains( 'cok-aberta' ) ? -larguraAcoes( li ) : 0, dx: 0, lado: null };
	}, { passive: true } );
	document.addEventListener( 'touchmove', function ( ev ) {
		if ( ! arr ) {
			return;
		}
		var dx = ev.touches[0].clientX - arr.x0;
		var dy = ev.touches[0].clientY - arr.y0;
		if ( null === arr.lado ) {
			if ( Math.abs( dx ) < 8 && Math.abs( dy ) < 8 ) {
				return;
			}
			arr.lado = Math.abs( dx ) > Math.abs( dy ) ? 'h' : 'v';
		}
		if ( 'h' !== arr.lado ) {
			return;
		}
		var w = larguraAcoes( arr.li );
		arr.dx = dx;
		posicionar( arr.li, Math.max( -w - 24, Math.min( 0, arr.base + dx ) ), false );
	}, { passive: true } );
	document.addEventListener( 'touchend', function () {
		if ( ! arr ) {
			return;
		}
		if ( 'h' === arr.lado ) {
			var w = larguraAcoes( arr.li );
			var abre = arr.base + arr.dx < -w / 2;
			posicionar( arr.li, abre ? -w : 0, true );
			arr.li.setAttribute( 'data-arrastou', '1' );
			var li = arr.li;
			setTimeout( function () {
				li.removeAttribute( 'data-arrastou' );
			}, 400 );
		}
		arr = null;
	} );

	// "daqui pra frente" só aparece quando a pessoa corrige o valor de uma fixa.
	document.addEventListener( 'input', function ( ev ) {
		if ( ev.target.closest( '.cok-fl-pagar' ) && 'valor' === ev.target.name ) {
			var alc = ev.target.form.querySelector( '.cok-fl-alcance' );
			alc.hidden = ! ( alc.getAttribute( 'data-pode' ) && ev.target.value.trim() );
		}
	} );

	// Fechar: botão, toque no fundo escuro (o próprio dialog) ou Esc (nativo).
	document.addEventListener( 'click', function ( ev ) {
		var f = folha();
		if ( f && f.open && ( ev.target === f || ev.target.closest( '.cok-fl-fechar' ) ) ) {
			f.close();
		}
	} );

	// Pago ✓ e Apagar vão pelo admin-ajax e o Mês é trocado pelo novo (totais certos), sem recarregar.
	document.addEventListener( 'submit', function ( ev ) {
		var form = ev.target;
		var f = form.closest( '.cok-folha-lanc' );
		if ( ! f || ! window.fetch || ! window.FormData ) {
			return;
		}
		ev.preventDefault();
		var dados = new FormData( form );
		dados.set( 'action', 'carteiraok_rapido' );
		dados.set( '_rapido', f.getAttribute( 'data-nonce' ) );
		f.classList.add( 'cok-salvando' );
		fetch( f.getAttribute( 'data-ajax' ), { method: 'POST', body: dados, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( r ) {
				f.classList.remove( 'cok-salvando' );
				if ( ! r || ! r.success ) {
					aviso( ( r && r.data && r.data.msg ) || 'Não deu certo. Tente de novo.', true );
					return;
				}
				f.close();
				var atual = document.querySelector( '.cok-conteudo' );
				var abertos = [];
				atual.querySelectorAll( 'details[data-k][open]' ).forEach( function ( dt ) {
					abertos.push( dt.getAttribute( 'data-k' ) );
				} );
				var caixa = document.createElement( 'div' );
				caixa.innerHTML = r.data.html;
				var novo = caixa.firstElementChild;
				novo.querySelectorAll( 'details[data-k]' ).forEach( function ( dt ) {
					if ( abertos.indexOf( dt.getAttribute( 'data-k' ) ) >= 0 ) {
						dt.open = true;
					}
				} );
				atual.replaceWith( novo );
				document.querySelectorAll( '.cok-painel > .cok-caixa.cok-ok, .cok-painel > .cok-caixa.cok-erro' ).forEach( function ( c ) {
					c.remove();
				} );
				aviso( r.data.msg );
			} )
			.catch( function () {
				f.classList.remove( 'cok-salvando' );
				aviso( 'Sem conexão agora. Tente de novo.', true );
			} );
	} );

	// Cartões: ordenar e filtrar as compras da fatura (sem recarregar a página).
	( function () {
		var caixa = document.querySelector( '[data-fatura-filtros]' );
		var lista = document.querySelector( '.cok-fatura-lista' );
		if ( ! caixa || ! lista ) {
			return;
		}
		var linhas = [].slice.call( lista.children );
		linhas.forEach( function ( li, n ) { li.setAttribute( 'data-i', n ); } );
		function campo( nome ) { return caixa.querySelector( '[data-f="' + nome + '"]' ); }
		function norm( t ) { return ( t || '' ).toLowerCase().normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ); }
		function reais( c ) { return 'R$ ' + ( c / 100 ).toLocaleString( 'pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 } ); }
		var ordens = {
			'data': function ( a, b ) { return a.d < b.d ? -1 : a.d > b.d ? 1 : a.i - b.i; },
			'data-desc': function ( a, b ) { return a.d < b.d ? 1 : a.d > b.d ? -1 : b.i - a.i; },
			'maior': function ( a, b ) { return b.v - a.v || a.i - b.i; },
			'menor': function ( a, b ) { return a.v - b.v || a.i - b.i; },
			'nome': function ( a, b ) { return a.n.localeCompare( b.n, 'pt-BR' ) || a.i - b.i; },
			'cat': function ( a, b ) { return a.g.localeCompare( b.g, 'pt-BR' ) || a.i - b.i; }
		};
		var guardada = '';
		try { guardada = window.localStorage.getItem( 'cokFaturaOrdem' ) || ''; } catch ( e ) {}
		if ( guardada && ordens[ guardada ] ) {
			campo( 'ordem' ).value = guardada;
		}
		function aplicar() {
			var busca = norm( campo( 'busca' ).value.trim() );
			var tipo = campo( 'tipo' ).value;
			var quem = campo( 'quem' ) ? campo( 'quem' ).value : '';
			var cat = campo( 'cat' ) ? campo( 'cat' ).value : '';
			var ordem = campo( 'ordem' ).value;
			var dados = linhas.map( function ( li ) {
				return {
					li: li,
					i: parseInt( li.getAttribute( 'data-i' ), 10 ),
					v: parseInt( li.getAttribute( 'data-v' ), 10 ) || 0,
					d: li.getAttribute( 'data-d' ) || '',
					n: norm( li.getAttribute( 'data-n' ) ),
					g: li.getAttribute( 'data-g' ) || '',
					t: li.getAttribute( 'data-t' ) || '',
					p: li.getAttribute( 'data-p' ) === '1'
				};
			} );
			var ok = dados.filter( function ( x ) {
				return ( ! busca || x.n.indexOf( busca ) >= 0 || norm( x.g ).indexOf( busca ) >= 0 || norm( x.t ).indexOf( busca ) >= 0 )
					&& ( ! tipo || ( tipo === 'parcelada' ) === x.p )
					&& ( ! quem || x.t === quem )
					&& ( ! cat || x.g === cat );
			} );
			dados.forEach( function ( x ) { x.li.hidden = ok.indexOf( x ) < 0; } );
			ok.sort( ordens[ ordem ] || ordens.data ).forEach( function ( x ) { lista.appendChild( x.li ); } );
			dados.filter( function ( x ) { return ok.indexOf( x ) < 0; } ).forEach( function ( x ) { lista.appendChild( x.li ); } );
			var filtrado = ok.length !== dados.length;
			var soma = ok.reduce( function ( s, x ) { return s + x.v; }, 0 );
			campo( 'res' ).textContent = filtrado ? ok.length + ' de ' + dados.length + ' compras · ' + reais( soma ) : dados.length + ' compras';
			campo( 'limpar' ).hidden = ! ( filtrado || busca );
			if ( ! ok.length ) {
				campo( 'res' ).textContent = 'Nenhuma compra com esse filtro.';
			}
			try { window.localStorage.setItem( 'cokFaturaOrdem', ordem ); } catch ( e ) {}
		}
		caixa.addEventListener( 'input', aplicar );
		caixa.addEventListener( 'change', aplicar );
		campo( 'limpar' ).addEventListener( 'click', function () {
			campo( 'busca' ).value = '';
			[ 'tipo', 'quem', 'cat' ].forEach( function ( n ) { if ( campo( n ) ) { campo( n ).value = ''; } } );
			aplicar();
		} );
		aplicar();
	} )();
} )();

/* Editar compra parcelada: no cartão a data é a da compra e não há intervalo; fora dele é a da 1ª parcela. */
( function () {
	document.querySelectorAll( '.cok-compra-toda' ).forEach( function ( c ) {
		var meio = c.querySelector( 'select[name="meio_id"]' );
		var rot  = c.querySelector( '.cok-compra-data' );
		function ver() {
			var op = meio.options[ meio.selectedIndex ];
			var cartao = !! op && op.getAttribute( 'data-tipo' ) === 'cartao';
			rot.textContent = rot.getAttribute( cartao ? 'data-cartao' : 'data-outro' );
			c.querySelector( '.cok-compra-intervalo' ).hidden = cartao;
			c.querySelector( '.cok-compra-cartao' ).hidden = ! cartao;
		}
		meio.addEventListener( 'change', ver );
		ver();
	} );
} )();

/* Lançar › Empréstimo: troca de formulário e conta dos juros (o que paga menos o que recebe). */
( function () {
	var emp = document.querySelector( '.cok-form-emprestimo' );
	var comum = document.querySelector( '.cok-form-lancar' );
	if ( ! emp || ! comum ) {
		return;
	}
	var ultimo = 'saida';
	function campo( n ) { return emp.querySelector( '[name="' + n + '"]' ); }
	function marcar( form, nome, valor ) {
		var r = form.querySelector( 'input[name="' + nome + '"][value="' + valor + '"]' );
		if ( r ) { r.checked = true; }
		return r;
	}
	// Leva o que já foi digitado (valor, descrição, pessoa) de um formulário para o outro.
	function levar( de, para ) {
		[ 'valor', 'descricao', 'titular_id' ].forEach( function ( n ) {
			var a = de.querySelector( '[name="' + n + '"]' ), b = para.querySelector( '[name="' + n + '"]' );
			if ( a && b && a.value ) { b.value = a.value; }
		} );
	}
	function abrir( emprestimo ) {
		emp.classList.toggle( 'cok-oculto', ! emprestimo );
		comum.classList.toggle( 'cok-oculto', emprestimo );
	}
	comum.querySelectorAll( 'input[name="tipo"]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			if ( r.value !== 'emprestimo' ) {
				ultimo = r.value;
				return;
			}
			levar( comum, emp );
			marcar( comum, 'tipo', ultimo ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
			marcar( emp, 'tela', 'emprestimo' ).focus();
			abrir( true );
			emp.querySelector( '[name="tela"]:checked' ).focus();
			conta();
		} );
	} );
	emp.querySelectorAll( 'input[name="tela"]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			if ( r.value === 'emprestimo' ) {
				return;
			}
			levar( emp, comum );
			var c = marcar( comum, 'tipo', r.value );
			marcar( emp, 'tela', 'emprestimo' );
			abrir( false );
			c.focus();
			c.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	} );

	// Mesma leitura do servidor: o último separador com 1 ou 2 casas é o dos centavos.
	function centavos( txt ) {
		var t = String( txt || '' ).replace( /[^0-9.,]/g, '' );
		var v = t.lastIndexOf( ',' ), p = t.lastIndexOf( '.' );
		if ( v > p ) {
			t = t.replace( /\./g, '' ).replace( ',', '.' );
		} else if ( p >= 0 ) {
			t = t.replace( /,/g, '' );
			if ( t.length - t.lastIndexOf( '.' ) - 1 === 3 || t.split( '.' ).length > 2 ) {
				t = t.replace( /\./g, '' );
			}
		}
		return Math.round( ( parseFloat( t ) || 0 ) * 100 );
	}
	function reais( c ) {
		return 'R$ ' + ( c / 100 ).toLocaleString( 'pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}
	// Juros ao mês de n parcelas iguais, a 1ª um mês depois (busca por metade).
	function taxa( recebe, parcela, n ) {
		var a = 0, b = 1;
		for ( var i = 0; i < 60; i++ ) {
			var m = ( a + b ) / 2;
			if ( parcela * ( 1 - Math.pow( 1 + m, -n ) ) / m > recebe ) { a = m; } else { b = m; }
		}
		return a;
	}
	function conta() {
		var op = campo( 'meio_id' ).options[ campo( 'meio_id' ).selectedIndex ];
		var cartao = !! op && op.getAttribute( 'data-tipo' ) === 'cartao';
		emp.querySelector( '.cok-emp-int' ).hidden = cartao;
		emp.querySelector( '.cok-emp-data' ).textContent = cartao ? 'Data da compra no cartão (define a 1ª fatura)' : 'Data da 1ª parcela';
		campo( 'data_parcela' ).min = campo( 'data' ).value; // a 1ª parcela nunca antes do dinheiro entrar
		var box = emp.querySelector( '.cok-emp-conta' );
		var recebe = centavos( campo( 'valor' ).value ), parcela = centavos( campo( 'valor_parcela' ).value ), n = parseInt( campo( 'parcelas' ).value, 10 ) || 0;
		box.hidden = ! ( recebe && parcela && n );
		if ( box.hidden ) {
			return;
		}
		var total = parcela * n, juros = total - recebe;
		box.classList.toggle( 'cok-emp-atencao', juros < 0 );
		box.textContent = '';
		function linha( a, b ) {
			var l = document.createElement( 'span' ), s = document.createElement( 'strong' );
			l.textContent = a;
			s.textContent = b;
			l.appendChild( s );
			box.appendChild( l );
		}
		linha( 'Total a pagar ', reais( total ) );
		if ( juros < 0 ) {
			linha( 'Atenção: as parcelas somam menos do que você recebe. ', 'Confira os valores.' );
			return;
		}
		linha( 'Juros ', reais( juros ) + ' (' + ( juros / recebe * 100 ).toLocaleString( 'pt-BR', { maximumFractionDigits: 1 } ) + '%)' );
		if ( juros > 0 && ( cartao || ( campo( 'intervalo_unid' ).value === 'mes' && campo( 'intervalo_qtd' ).value === '1' ) ) ) {
			linha( 'Taxa, cerca de ', ( taxa( recebe, parcela, n ) * 100 ).toLocaleString( 'pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 2 } ) + '% ao mês' );
		}
	}
	emp.addEventListener( 'input', conta );
	emp.addEventListener( 'change', conta );
	conta();
} )();

/* Minha conta em abas (0.49.0). O endereço guarda a parte (#parte-celular); um link para algo de dentro
   (#celular, #cartoes-iphone, #localizacao, #claude...) abre a parte que o contém. */
( function () {
	var nav = document.querySelector( '.cok-subabas' );
	if ( ! nav ) {
		return;
	}
	var partes = Array.prototype.slice.call( document.querySelectorAll( '.cok-parte' ) );
	var links  = Array.prototype.slice.call( nav.querySelectorAll( 'a[data-parte]' ) );
	document.documentElement.classList.add( 'cok-js-abas' );
	function mostrar( p ) {
		partes.forEach( function ( s ) { s.hidden = s.getAttribute( 'data-parte' ) !== p; } );
		links.forEach( function ( a ) {
			var at = a.getAttribute( 'data-parte' ) === p;
			a.classList.toggle( 'ativa', at );
			if ( at && a.scrollIntoView ) { a.scrollIntoView( { block: 'nearest', inline: 'center' } ); }
		} );
	}
	function daHash() {
		var id = decodeURIComponent( ( location.hash || '' ).slice( 1 ) );
		var el = id ? document.getElementById( id ) : null;
		var sec = el ? ( el.classList.contains( 'cok-parte' ) ? el : el.closest( '.cok-parte' ) ) : null;
		mostrar( sec ? sec.getAttribute( 'data-parte' ) : partes[0].getAttribute( 'data-parte' ) );
		if ( el && sec && el !== sec ) { setTimeout( function () { el.scrollIntoView( { block: 'start' } ); }, 0 ); }
		else { window.scrollTo( 0, 0 ); }
	}
	links.forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			mostrar( a.getAttribute( 'data-parte' ) );
			if ( history.replaceState ) { history.replaceState( null, '', '#parte-' + a.getAttribute( 'data-parte' ) ); }
		} );
	} );
	window.addEventListener( 'hashchange', daHash );
	daHash();
} )();

/* Conferência da fatura: o cartão, o mês e o ajuste escolhidos em cima valem também para o botão Gravar,
   mesmo sem tocar em Atualizar (antes a fatura era gravada sem cartão). */
( function () {
	var gravar = document.querySelector( 'form.cok-conferir' );
	var topo   = document.querySelector( 'form.cok-form-linha input[name="aba"][value="conferir"]' );
	topo = topo ? topo.form : null;
	if ( ! gravar || ! topo ) { return; }
	[ 'meio', 'comp', 'ajuste' ].forEach( function ( nome ) {
		var de = topo.elements[ nome ], para = gravar.elements[ nome ];
		if ( ! de || ! para ) { return; }
		var copiar = function () { para.value = de.value; };
		de.addEventListener( 'change', copiar );
		de.addEventListener( 'input', copiar );
	} );
} )();

/* Orçamento: preenche os limites vazios dos grupos (não os subgrupos) com a média, para a pessoa ajustar e salvar. */
( function () {
	var b = document.querySelector( '[data-orc-media]' );
	if ( ! b ) { return; }
	b.addEventListener( 'click', function () {
		b.closest( 'form' ).querySelectorAll( '.cok-orc-grupo > .cok-orc-campo input[data-media]' ).forEach( function ( i ) {
			if ( ! i.value.trim() ) { i.value = i.getAttribute( 'data-media' ); }
		} );
	} );
} )();

/* Guia do primeiro acesso. */
( function () {
	var d = document.querySelector( 'dialog.cok-guia' );
	if ( ! d || ! d.showModal ) { return; }
	var telas = d.querySelectorAll( '[data-guia]' ), pontos = d.querySelectorAll( '.cok-guia-pontos i' );
	var segue = d.querySelector( '[data-guia-segue]' ), fim = d.querySelector( '[data-guia-fim]' ), pular = d.querySelector( '[data-guia-pular]' ), n = 0;
	function mostrar() {
		var ultima = n === telas.length - 1;
		telas.forEach( function ( t, i ) { t.hidden = i !== n; } );
		pontos.forEach( function ( p, i ) { p.classList.toggle( 'ativa', i === n ); } );
		segue.hidden = ultima;
		fim.hidden = ! ultima;
		pular.textContent = ultima ? 'Depois' : 'Pular';
	}
	segue.addEventListener( 'click', function () { n++; mostrar(); } );
	pular.addEventListener( 'click', function () { d.close(); } );
	mostrar();
	d.showModal();
} )();
