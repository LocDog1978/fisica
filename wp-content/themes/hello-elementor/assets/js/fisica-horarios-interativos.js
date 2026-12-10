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
    let slots = new Map();
    let consecutiveSlots = new Set();
    let slotsByPeriod = new Map();
    let conflicts = new Set();

    const textMatches = ( value, query ) => String( value ?? '' ).toLocaleLowerCase( 'pt-BR' ).includes( query );
    const subjectKey = ( lesson ) => lesson.codigo
        ? 'codigo:' + String( lesson.codigo ).replace( /\s+/g, '' ).toLocaleUpperCase( 'pt-BR' )
        : 'nome:' + lesson.disciplina.trim().toLocaleLowerCase( 'pt-BR' );
    const familyKey = ( lesson ) => JSON.stringify( [
        lesson.disciplina.trim().replace( /\s+/g, ' ' ).toLocaleLowerCase( 'pt-BR' ),
        lesson.codigo ? String( lesson.codigo ).replace( /\s+/g, '' ).toLocaleUpperCase( 'pt-BR' ) : '',
        lesson.periodo, lesson.turma || lesson.id
    ] );
    const groupKey = ( lesson ) => JSON.stringify( [ familyKey( lesson ), lesson.sala || '' ] );
    const dayKey = ( lesson ) => JSON.stringify( [ lesson.dia, lesson.data || '' ] );
    // Used only to order consecutive sequences; each occurrence keeps its own card.
    const visualKey = ( lesson ) => JSON.stringify( [ groupKey( lesson ), lesson.professor || '', dayKey( lesson ) ] );
    const dateKey = ( lesson ) => ( lesson.data || '' ).split( '/' ).reverse().join( '-' );
    const chronological = ( a, b ) => dateKey( a ).localeCompare( dateKey( b ) ) || a.dia - b.dia || a.inicio.localeCompare( b.inicio ) || a.fim.localeCompare( b.fim ) || a.disciplina.localeCompare( b.disciplina );

    function consecutive( previous, next ) {
        if ( previous.fim > next.inicio ) {
            return false;
        }
        if ( previous.fim === next.inicio ) {
            return true;
        }
        const definitions = slotsByPeriod.get( previous.periodo );
        const officialSlots = definitions?.slots || slots;
        const sequence = definitions?.sequence || consecutiveSlots;
        const first = officialSlots.get( previous.slot );
        const second = officialSlots.get( next.slot );
        return sequence.has( previous.slot + ':' + next.slot ) &&
            first?.inicio === previous.inicio && first.fim === previous.fim &&
            second?.inicio === next.inicio && second.fim === next.fim;
    }

    function blocksFor( times ) {
        const blocks = [];
        times.forEach( ( lesson ) => {
            const block = blocks[ blocks.length - 1 ];
            if ( block && consecutive( block[ block.length - 1 ], lesson ) ) {
                block.push( lesson );
            } else {
                blocks.push( [ lesson ] );
            }
        } );
        return blocks;
    }

    function card( lesson ) {
        return `<article class="lesson wp-exclude-emoji" data-lesson-id="${esc( lesson.id )}"><h3>${esc( lesson.disciplina )}</h3><span class="pill">${esc( lesson.periodo )}</span> ${lesson.turma ? `<span class="pill">Turma ${esc( lesson.turma )}</span>` : ''}<p><b>🕒 ${dias[ lesson.dia ]} · ${esc( lesson.inicio )}–${esc( lesson.fim )}</b></p><p>📍 ${esc( lesson.sala || 'Sala não informada' )}</p><p>👤 ${esc( lesson.professor || 'Professor não informado' )}</p>${lesson.codigo ? `<p>Código: ${esc( lesson.codigo )}</p>` : ''}${lesson.data ? `<p>Data: ${esc( lesson.data )}</p>` : ''}${lesson.observacoes ? `<p>${esc( lesson.observacoes )}</p>` : ''}${conflicts.has( lesson.id ) ? '<p data-horarios-conflict>Sobreposição de horários para esta disciplina e turma na fonte; confira com a coordenação.</p>' : ''}</article>`;
    }

    function orderedCards( lessons ) {
        const groups = new Map();
        lessons.forEach( ( lesson ) => {
            const key = visualKey( lesson );
            if ( ! groups.has( key ) ) {
                groups.set( key, [] );
            }
            groups.get( key ).push( lesson );
        } );
        const sequences = [ ...groups.values() ].flatMap( ( times ) => blocksFor( times.sort( chronological ) ) );
        return sequences.sort( ( first, second ) => chronological( first[0], second[0] ) )
            .flatMap( ( sequence ) => sequence.map( card ) ).join( '' );
    }

    function render() {
        if ( data === null ) {
            return;
        }
        const query = controls.q.value.toLocaleLowerCase( 'pt-BR' ).trim();
        const period = controls.periodo.value;
        const day = controls.dia.value;
        const shift = controls.turno.value;
        // A subject query also finds its other explicitly coded types of class.
        // Searches matching only a teacher, room or note retain the existing behavior.
        const subjects = new Set( query ? data.filter( ( lesson ) =>
            textMatches( lesson.disciplina, query ) || textMatches( lesson.codigo, query )
        ).map( subjectKey ) : [] );
        const lessons = data.filter( ( lesson ) =>
            ( ! period || lesson.periodo === period ) &&
            ( ! day || lesson.dia === Number( day ) ) &&
            ( ! shift || lesson.slot.startsWith( shift ) ) &&
            ( ! query || subjects.has( subjectKey( lesson ) ) || [ lesson.disciplina, lesson.professor, lesson.sala, lesson.turma, lesson.periodo, lesson.codigo, lesson.data, lesson.observacoes ].some( ( value ) => textMatches( value, query ) ) )
        ).sort( chronological );

        count.textContent = `${lessons.length} tempos de aula encontrados`;
        const visibleDays = dias.map( ( name, index ) => ( { name, index } ) ).filter( ( dayItem ) => dayItem.index < 5 || data.some( ( lesson ) => lesson.dia === dayItem.index ) );
        const renderDay = ( index ) => {
            const times = lessons.filter( ( lesson ) => lesson.dia === index );
            return orderedCards( times ) || '<p class="count">Sem aulas</p>';
        };
        results.innerHTML = ! lessons.length
            ? '<div class="empty">Nenhuma aula encontrada. Experimente alterar os filtros.</div>'
            : '<div class="days">' + visibleDays.map( ( dayItem ) => `<div class="day"><h3>${dayItem.name}</h3>${renderDay( dayItem.index )}</div>` ).join( '' ) + '</div>';
    }

    function applySnapshot( snapshot ) {
        const time = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
        const sequence = snapshot?.slots ?? [];
        const periodSequences = snapshot?.slots_por_periodo ?? {};
        const validSequence = ( items ) => Array.isArray( items ) && items.every( ( slot, index ) => slot && typeof slot.slot === 'string' && /^[MTN]\d+$/.test( slot.slot ) &&
            time.test( slot.inicio ) && time.test( slot.fim ) && slot.inicio < slot.fim && ( ! index || items[index - 1].fim <= slot.inicio ) ) &&
            new Set( items.map( ( slot ) => slot.slot ) ).size === items.length;
        if ( ! snapshot || ! Array.isArray( snapshot.lessons ) || typeof snapshot.version !== 'string' ||
            ! snapshot.lessons.every( ( lesson ) => lesson && typeof lesson.id === 'string' && lesson.id &&
                Number.isInteger( lesson.dia ) && lesson.dia >= 0 && lesson.dia < dias.length &&
                typeof lesson.disciplina === 'string' && lesson.disciplina.trim() && typeof lesson.periodo === 'string' &&
                typeof lesson.slot === 'string' && /^[MTN]\d+$/.test( lesson.slot ) &&
                [ 'codigo', 'turma', 'sala', 'professor', 'data', 'observacoes' ].every( ( field ) => lesson[field] == null || typeof lesson[field] === 'string' ) &&
                time.test( lesson.inicio ) && time.test( lesson.fim ) && lesson.inicio < lesson.fim ) ||
            new Set( snapshot.lessons.map( ( lesson ) => lesson.id ) ).size !== snapshot.lessons.length ||
            ! validSequence( sequence ) || ! periodSequences || typeof periodSequences !== 'object' || Array.isArray( periodSequences ) ||
            ! Object.values( periodSequences ).every( validSequence ) ) {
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
            slots = new Map( sequence.map( ( slot ) => [ slot.slot, slot ] ) );
            consecutiveSlots = new Set();
            sequence.forEach( ( slot, index ) => {
                const next = sequence[ index + 1 ];
                if ( next && slot.slot[0] === next.slot[0] && Number( next.slot.slice( 1 ) ) === Number( slot.slot.slice( 1 ) ) + 1 && slot.fim <= next.inicio ) {
                    consecutiveSlots.add( slot.slot + ':' + next.slot );
                }
            } );
            slotsByPeriod = new Map( Object.entries( periodSequences ).map( ( [ period, items ] ) => {
                const pairs = items.slice( 0, -1 ).map( ( slot, index ) => slot.slot[0] === items[index + 1].slot[0] && Number( items[index + 1].slot.slice( 1 ) ) === Number( slot.slot.slice( 1 ) ) + 1 && slot.fim <= items[index + 1].inicio
                    ? slot.slot + ':' + items[index + 1].slot : '' ).filter( Boolean );
                return [ period, { slots: new Map( items.map( ( slot ) => [ slot.slot, slot ] ) ), sequence: new Set( pairs ) } ];
            } ) );
            conflicts = new Set();
            data.forEach( ( lesson, index ) => {
                if ( ! lesson.turma ) return;
                data.slice( index + 1 ).forEach( ( other ) => {
                    if ( familyKey( lesson ) === familyKey( other ) && dayKey( lesson ) === dayKey( other ) && lesson.inicio < other.fim && other.inicio < lesson.fim ) {
                        conflicts.add( lesson.id );
                        conflicts.add( other.id );
                    }
                } );
            } );
            version = snapshot.version;
            const selectedDay = controls.dia.value;
            controls.dia.innerHTML = '<option value="">Todos os dias</option>' + dias.map( ( day, index ) => ( { day, index } ) )
                .filter( ( item ) => item.index < 5 || data.some( ( lesson ) => lesson.dia === item.index ) || String( item.index ) === selectedDay )
                .map( ( item ) => `<option value="${item.index}">${item.day}</option>` ).join( '' );
            controls.dia.value = selectedDay;
            subtitle.textContent = `Planejamento acadêmico ${snapshot.semestre || ''} · Consulte disciplinas, turmas, professores e salas`;
            const scroll = new Map( [ ...results.querySelectorAll( '.days' ) ].map( ( grid ) => [ grid.closest( '[data-horarios-group]' )?.dataset.groupKey || 'general', grid.scrollLeft ] ) );
            render();
            results.querySelectorAll( '.days' ).forEach( ( grid ) => {
                grid.scrollLeft = scroll.get( grid.closest( '[data-horarios-group]' )?.dataset.groupKey || 'general' ) || 0;
            } );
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
