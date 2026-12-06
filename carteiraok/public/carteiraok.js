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
		var original = valor.getAttribute( 'data-original' ) || '';
		function ver() {
			escolha.hidden = valor.value.trim() === '' || valor.value.trim() === original;
		}
		valor.addEventListener( 'input', ver );
		ver();
	} );
} )();
