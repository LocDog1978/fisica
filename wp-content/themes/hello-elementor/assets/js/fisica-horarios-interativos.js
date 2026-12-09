( function () {
    'use strict';

    const root = document.querySelector( '[data-fisica-horarios]' );
    if ( ! root ) {
        return;
    }

    const dias = [ 'Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado', 'Domingo' ];
    const controls = Object.fromEntries(
        [ 'q', 'periodo', 'dia', 'turno' ].map( ( id ) => [ id, root.querySelector( '[data-horarios-control="' + id + '"]' ) ] )
    );
    const results = root.querySelector( '[data-horarios-results]' );
    const count = root.querySelector( '[data-horarios-count]' );
    const status = root.querySelector( '[data-horarios-status]' );
    const subtitle = root.querySelector( '[data-horarios-subtitle]' );
    const esc = ( value ) => String( value ?? '' ).replace( /[&<>"']/g, ( character ) => ( {
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[ character ] ) );
    let data = null;
    let version = '';
    let inFlight = false;

    function card( lesson ) {
        return `<article class="lesson wp-exclude-emoji" data-lesson-id="${esc( lesson.id )}"><h3>${esc( lesson.disciplina )}</h3><span class="pill">${esc( lesson.periodo )}</span> ${lesson.turma ? `<span class="pill">Turma ${esc( lesson.turma )}</span>` : ''}<p><b>🕒 ${dias[ lesson.dia ]} · ${esc( lesson.inicio )}–${esc( lesson.fim )}</b></p><p>📍 ${esc( lesson.sala || 'Sala não informada' )}</p><p>👤 ${esc( lesson.professor || 'Professor não informado' )}</p>${lesson.codigo ? `<p>Código: ${esc( lesson.codigo )}</p>` : ''}${lesson.data ? `<p>Data: ${esc( lesson.data )}</p>` : ''}${lesson.observacoes ? `<p>${esc( lesson.observacoes )}</p>` : ''}</article>`;
    }

    function render() {
        if ( data === null ) {
            return;
        }
        const query = controls.q.value.toLocaleLowerCase( 'pt-BR' ).trim();
        const period = controls.periodo.value;
        const day = controls.dia.value;
        const shift = controls.turno.value;
        const lessons = data.filter( ( lesson ) =>
            ( ! period || lesson.periodo === period ) &&
            ( ! day || lesson.dia === Number( day ) ) &&
            ( ! shift || lesson.slot.startsWith( shift ) ) &&
            ( ! query || [ lesson.disciplina, lesson.professor, lesson.sala, lesson.turma, lesson.periodo, lesson.codigo, lesson.data, lesson.observacoes ].some( ( value ) => String( value ?? '' ).toLocaleLowerCase( 'pt-BR' ).includes( query ) ) )
        ).sort( ( first, second ) => first.dia - second.dia || first.inicio.localeCompare( second.inicio ) || first.disciplina.localeCompare( second.disciplina ) );

        count.textContent = `${lessons.length} registros de horário encontrados`;
        const visibleDays = dias.map( ( name, index ) => ( { name, index } ) ).filter( ( dayItem ) => dayItem.index < 5 || data.some( ( lesson ) => lesson.dia === dayItem.index ) );
        results.innerHTML = ! lessons.length
            ? '<div class="empty">Nenhuma aula encontrada. Experimente alterar os filtros.</div>'
            : '<div class="days">' + visibleDays.map( ( dayItem ) => `<div class="day"><h3>${dayItem.name}</h3>${lessons.filter( ( lesson ) => lesson.dia === dayItem.index ).map( card ).join( '' ) || '<p class="count">Sem aulas</p>'}</div>` ).join( '' ) + '</div>';
    }

    function applySnapshot( snapshot ) {
        const time = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
        if ( ! snapshot || ! Array.isArray( snapshot.lessons ) || typeof snapshot.version !== 'string' ||
            ! snapshot.lessons.every( ( lesson ) => lesson && typeof lesson.id === 'string' && lesson.id &&
                Number.isInteger( lesson.dia ) && lesson.dia >= 0 && lesson.dia < dias.length &&
                typeof lesson.disciplina === 'string' && lesson.disciplina.trim() && typeof lesson.periodo === 'string' &&
                typeof lesson.slot === 'string' && /^[MTN]\d+$/.test( lesson.slot ) &&
                time.test( lesson.inicio ) && time.test( lesson.fim ) && lesson.inicio < lesson.fim ) ||
            new Set( snapshot.lessons.map( ( lesson ) => lesson.id ) ).size !== snapshot.lessons.length ) {
            throw new Error( 'Invalid timetable data' );
        }
        if ( data === null || snapshot.version !== version ) {
            const selected = controls.periodo.value;
            const periods = [ ...new Set( snapshot.lessons.map( ( lesson ) => lesson.periodo ) ) ];
            if ( selected && ! periods.includes( selected ) ) {
                periods.push( selected );
            }
            controls.periodo.innerHTML = '<option value="">Todos os períodos e grupos</option>' + periods.map( ( period ) => `<option value="${esc( period )}">${esc( period )}</option>` ).join( '' );
            controls.periodo.value = selected;
            data = snapshot.lessons;
            version = snapshot.version;
            const selectedDay = controls.dia.value;
            controls.dia.innerHTML = '<option value="">Todos os dias</option>' + dias.map( ( day, index ) => ( { day, index } ) )
                .filter( ( item ) => item.index < 5 || data.some( ( lesson ) => lesson.dia === item.index ) || String( item.index ) === selectedDay )
                .map( ( item ) => `<option value="${item.index}">${item.day}</option>` ).join( '' );
            controls.dia.value = selectedDay;
            subtitle.textContent = `Planejamento acadêmico ${snapshot.semestre || ''} · Consulte disciplinas, turmas, professores e salas`;
            const scroll = results.querySelector( '.days' )?.scrollLeft || 0;
            render();
            const grid = results.querySelector( '.days' );
            if ( grid ) {
                grid.scrollLeft = scroll;
            }
        }
        status.textContent = snapshot.stale
            ? 'Sincronização temporariamente indisponível. Exibindo a última versão válida; nova tentativa automática em até 30 segundos.'
            : 'Sincronização automática a cada 30 segundos.';
        root.setAttribute( 'aria-busy', 'false' );
    }

    async function load() {
        if ( inFlight ) {
            return;
        }
        inFlight = true;
        const controller = new AbortController();
        const timeout = window.setTimeout( () => controller.abort(), 20000 );
        try {
            const url = new URL( root.dataset.source, window.location.href );
            url.searchParams.set( '_', Date.now() );
            const response = await fetch( url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal } );
            if ( ! response.ok ) {
                throw new Error( 'Timetable request failed' );
            }
            applySnapshot( await response.json() );
        } catch ( error ) {
            status.textContent = 'Sincronização temporariamente indisponível. Nova tentativa automática em até 30 segundos.';
            if ( data === null ) {
                count.textContent = '';
                results.innerHTML = '<div class="empty">Aguardando a leitura da planilha de horários. Uma nova tentativa será feita automaticamente.</div>';
            }
        } finally {
            window.clearTimeout( timeout );
            inFlight = false;
            root.setAttribute( 'aria-busy', 'false' );
        }
    }

    controls.dia.innerHTML = '<option value="">Todos os dias</option>' + dias.slice( 0, 5 ).map( ( day, index ) => `<option value="${index}">${day}</option>` ).join( '' );
    Object.values( controls ).forEach( ( control ) => control.addEventListener( 'input', render ) );
    root.querySelector( '[data-horarios-clear]' ).addEventListener( 'click', () => {
        Object.values( controls ).forEach( ( control ) => { control.value = ''; } );
        render();
    } );
    try {
        applySnapshot( JSON.parse( root.querySelector( '[data-horarios-snapshot]' ).textContent ) );
    } catch ( error ) {
        // A fresh installation has no snapshot until the first successful server request.
    }
    window.setInterval( load, 30000 );
    document.addEventListener( 'visibilitychange', () => {
        if ( ! document.hidden ) {
            load();
        }
    } );
    window.addEventListener( 'online', load );
    load();
}() );
