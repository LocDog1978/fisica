/* Browser regression tests: simulated updates never modify the official spreadsheet. */
if (new URLSearchParams(location.search).has('live')) {
    window.setTimeout(async () => {
        const report = document.querySelector('#report');
        const reports = [];
        try {
            const response = await fetch('../../?rest_route=/fisica/v1/horarios', {cache:'no-store'});
            if (!response.ok) throw new Error('Live endpoint failed');
            const snapshot = await response.json();
            const byId = new Map(snapshot.lessons.map(l=>[l.id,l]));
            const key = l => JSON.stringify([l.disciplina,l.codigo||'',l.periodo,l.turma||l.id,l.professor||'',l.sala||'',l.dia,l.data||'']);
            for (const width of [1440,768,390]) {
                const checks = [];
                const check = (condition,name) => { if (!condition) throw new Error(width+': '+name); checks.push(name); };
                const frame = document.createElement('iframe'); frame.width=width; frame.height=1000;
                const loaded = new Promise(resolve=>frame.onload=resolve);
                frame.src='../../?page_id=299'; document.body.append(frame); await loaded;
                const doc = frame.contentDocument, root=doc.querySelector('[data-fisica-horarios]');
                const rows = () => [...root.querySelectorAll('[data-lesson-id]')];
                const cards = () => [...root.querySelectorAll('.lesson')];
                const set = (name,value) => {const c=root.querySelector(`[data-horarios-control="${name}"]`);c.value=value;c.dispatchEvent(new frame.contentWindow.Event('input'));};
                const chronological=(a,b)=>(a.data||'').split('/').reverse().join('-').localeCompare((b.data||'').split('/').reverse().join('-'))||a.dia-b.dia||a.inicio.localeCompare(b.inicio)||a.fim.localeCompare(b.fim)||a.disciplina.localeCompare(b.disciplina);
                const expectedOrder=lessons=>{
                    const groups=new Map(), sequences=[];
                    for(const lesson of lessons){const k=key(lesson);if(!groups.has(k))groups.set(k,[]);groups.get(k).push(lesson);}
                    for(const group of groups.values()){
                        let sequence=[];
                        for(const lesson of group.sort(chronological)){
                            const previous=sequence.at(-1);
                            const slotList=snapshot.slots_por_periodo?.[previous?.periodo]||snapshot.slots;
                            const index=slotList.findIndex(s=>s.slot===previous?.slot);
                            const current=slotList[index], next=slotList[index+1];
                            const official=previous&&index>=0&&next?.slot===lesson.slot&&previous.slot[0]===lesson.slot[0]&&Number(lesson.slot.slice(1))===Number(previous.slot.slice(1))+1&&current.inicio===previous.inicio&&current.fim===previous.fim&&next.inicio===lesson.inicio&&next.fim===lesson.fim;
                            if(previous&&!(previous.fim<=lesson.inicio&&(previous.fim===lesson.inicio||official))){sequences.push(sequence);sequence=[];}
                            sequence.push(lesson);
                        }
                        if(sequence.length)sequences.push(sequence);
                    }
                    return sequences.sort((a,b)=>chronological(a[0],b[0])).flat();
                };
                const verify = (expected,label) => {
                    const expectedIds = expected.map(l=>l.id).sort();
                    check(rows().map(r=>r.dataset.lessonId).sort().join()===expectedIds.join() && new Set(rows().map(r=>r.dataset.lessonId)).size===expected.length, 'all official occurrences appear exactly once: '+label);
                    check(cards().length===expected.length && cards().every(c=>c.matches('[data-lesson-id]') && !c.querySelector('.lesson')), 'one original individual card per occurrence: '+label);
                    for (const day of root.querySelectorAll('.day')) {
                        const actual=[...day.querySelectorAll('.lesson')].map(c=>byId.get(c.dataset.lessonId));
                        const dia=actual[0]?.dia;
                        const expectedDay=expected.filter(l=>l.dia===dia);
                        check(actual.map(l=>l.id).join()===expectedOrder(expectedDay).map(l=>l.id).join(), 'official same-subject sequences and chronological sequence order: '+label+' / '+day.querySelector('h3').textContent);
                    }
                };
                verify(snapshot.lessons,'complete timetable');
                check(snapshot.lessons.length===snapshot.abas.reduce((n,tab)=>n+tab.ocorrencias,0) && snapshot.abas.length===20, 'all twenty official tabs and every source occurrence preserved');
                check([...root.querySelector('[data-horarios-control="periodo"]').options].slice(1).map(o=>o.value).join()===snapshot.abas.map(tab=>tab.nome).join(), 'all requested period and category names populate the existing filter');
                check(!root.querySelector('[data-horarios-group-summary]')&&!root.querySelector('[data-horarios-block]'), 'no new visual wrappers, period summaries or per-card counters');
                for (const card of cards()) {
                    const l=byId.get(card.dataset.lessonId);
                    check(card.querySelector('h3').textContent===l.disciplina && [l.inicio+'–'+l.fim,l.codigo,l.professor,l.sala,'Turma '+l.turma].every(v=>card.textContent.includes(v)), 'original information preserved on individual card: '+l.origem);
                }
                const queryExpected=query=>{
                    const q=query.toLocaleLowerCase('pt-BR');
                    const codeKey=l=>l.codigo?l.codigo.replace(/\s+/g,'').toUpperCase():l.disciplina.toLocaleLowerCase('pt-BR');
                    const subjects=new Set(snapshot.lessons.filter(l=>[l.codigo,l.disciplina].some(v=>(v||'').toLocaleLowerCase('pt-BR').includes(q))).map(codeKey));
                    return snapshot.lessons.filter(l=>subjects.has(codeKey(l))||[l.disciplina,l.professor,l.sala,l.turma,l.periodo,l.codigo,l.data,l.observacoes].some(v=>(v||'').toLocaleLowerCase('pt-BR').includes(q)));
                };
                for (const code of new Set(snapshot.lessons.flatMap(l=>(l.codigo||'').split(' / ')).filter(Boolean))) {
                    set('q',code); verify(queryExpected(code),'code '+code);
                }
                set('q','');
                for (const name of ['professor','sala']) {
                    const value=snapshot.lessons[0][name]; set('q',value);
                    verify(queryExpected(value),name+' search');
                }
                set('q','');
                for (const dia of new Set(snapshot.lessons.map(l=>l.dia))) {
                    set('dia',String(dia)); verify(snapshot.lessons.filter(l=>l.dia===dia),'weekday '+dia);
                }
                set('dia','');
                for (const turno of ['M','T','N']) {
                    set('turno',turno); verify(snapshot.lessons.filter(l=>l.slot.startsWith(turno)),'shift '+turno);
                }
                set('turno','');
                for(const tab of snapshot.abas){
                    set('periodo',tab.nome);verify(snapshot.lessons.filter(l=>l.periodo===tab.nome),'period/category '+tab.nome);
                }
                set('periodo',''); set('q','Estrutura da Matéria II A');
                check(cards().length===12 && rows().length===12, 'all twelve theory and laboratory times keep individual cards');
                const theory=cards().filter(c=>c.querySelector('h3').textContent.includes('Teo.'));
                check(theory.length===6 && theory.every(c=>c.matches('[data-lesson-id]')), 'all six theory times remain individual cards');
                check(doc.documentElement.scrollWidth<=width, 'actual page retains responsive width');
                reports.push({width,result:'PASS',cards:snapshot.lessons.length,totalOccurrences:snapshot.lessons.length,checks});
            }
            report.textContent=JSON.stringify({result:'PASS',reports},null,2); document.title='PASS';
        } catch(error) {
            report.textContent=JSON.stringify({result:'FAIL',error:error.message,reports},null,2); document.title='FAIL';
        }
    },0);
} else {
window.setTimeout(async () => {
    const checks = [];
    const check = (condition, name) => { if (!condition) throw new Error(name); checks.push(name); };
    const root = document.querySelector('[data-fisica-horarios]');
    const control = name => root.querySelector(`[data-horarios-control="${name}"]`);
    const set = (name, value) => { control(name).value = value; control(name).dispatchEvent(new Event('input')); };
    const cards = () => [...root.querySelectorAll('.lesson')];
    const rows = () => [...root.querySelectorAll('[data-lesson-id]')];
    const cardWith = id => root.querySelector(`[data-lesson-id="${id}"]`).closest('.lesson');
    const change = async lessons => {
        testSnapshot = {...testSnapshot, lessons, version: testSnapshot.version + 'x'};
        await poll();
    };
    try {
        check(pollInterval === 30000, 'poll every 30 seconds');
        check(cards().length === 3 && new Set(rows().map(c => c.dataset.lessonId)).size === 3, 'multiple and simultaneous occurrences render individually');
        check(root.querySelectorAll('.day').length === 5, 'original five weekday columns');
        check(cards()[0].textContent.includes('Sala A') && cards()[1].textContent.includes('Sala B'), 'each simultaneous class keeps its room');
        set('turno', 'T'); check(cards().length === 1, 'shift filter');
        set('turno', ''); set('dia', '1'); check(cards().length === 0, 'weekday filter');
        set('dia', ''); set('q', 'Professor B'); check(cards().length === 1, 'teacher search');
        set('q', 'Sala A'); check(cards().length === 1, 'room search');
        root.querySelector('[data-horarios-clear]').click();
        check(cards().length === 3 && Object.values(Object.fromEntries(['q','periodo','dia','turno'].map(k=>[k,control(k).value]))).every(v=>v===''), 'clear filters');
        set('periodo', 'Grupo A'); set('q', 'Física'); control('q').focus();
        const changed = structuredClone(testLessons);
        Object.assign(changed[0], {professor:'Novo professor', sala:'Nova sala', turma:'9', inicio:'07:10', fim:'08:00', codigo:'FIS 01-12345', data:'10/12/2026', observacoes:'Observação de teste'});
        await change(changed);
        check(control('periodo').value === 'Grupo A' && control('q').value === 'Física' && document.activeElement === control('q'), 'automatic refresh preserves filters and focus');
        const updated = cardWith('a').textContent;
        check(['Novo professor','Nova sala','Turma 9','07:10–08:00','FIS 01-12345','10/12/2026','Observação de teste'].every(t=>updated.includes(t)), 'time, teacher, room, group, code, date and notes update without reload');
        set('q','');
        await change([...changed, {...changed[0], id:'d', disciplina:'Outra disciplina', dia:2, sala:'Outra sala'}]);
        check(cards().length === 4 && root.querySelectorAll('.day')[2].textContent.includes('Outra disciplina'), 'inclusion and changed weekday');
        await change(changed.filter(l=>l.id!=='b'));
        check(cards().length === 2 && !rows().some(c=>c.dataset.lessonId==='b'), 'deletion preserves other occurrences');
        const html = root.querySelector('[data-horarios-results]').innerHTML;
        for (const failure of ['network','http']) {
            testMode = failure; await poll();
            check(root.querySelector('[data-horarios-results]').innerHTML === html, failure+' keeps rendered classes');
        }
        testMode = 'valid'; testSnapshot.lessons = [{id:'bad'}]; testSnapshot.version += 'bad'; await poll();
        check(root.querySelector('[data-horarios-results]').innerHTML === html, 'malformed response keeps rendered classes');
        testSnapshot = {lessons: changed, version:'restored', semestre:'2026/2', stale:true}; await poll();
        check(cards().length === 3 && root.querySelector('[data-horarios-status]').textContent.includes('última versão válida'), 'server stale cache renders and reports outage');
        testSnapshot.stale = false; await poll();
        check(!root.querySelector('[data-horarios-status]').textContent.includes('indisponível'), 'automatic recovery');
        testMode = 'pending'; const pending = poll(); const before = testRequests; await poll();
        check(testRequests === before, 'overlapping browser requests suppressed');
        resolvePending({ok:true,json:async()=>testSnapshot}); await pending; testMode='valid';
        set('q','<img');
        await change([{...changed[0],disciplina:'<img src=x onerror=alert(1)>',observacoes:'<script>alert(1)</script>'}]);
        check(cards().length===1 && !root.querySelector('.lesson img') && !root.querySelector('.lesson script'), 'sheet content escaped as text');
        set('q','');
        await change([]);
        check(cards().length===0 && root.querySelector('.empty'), 'valid empty snapshot clears classes');
        check(control('periodo').value==='Grupo A', 'active group filter survives removal of last class');
        await change(changed);
        const columns = getComputedStyle(root.querySelector('.filters')).gridTemplateColumns.split(' ').length;
        check(columns === (innerWidth <= 480 ? 1 : innerWidth <= 800 ? 2 : 4), 'responsive filter columns');
        const grid = root.querySelector('.days');
        check(getComputedStyle(grid).display === (innerWidth <= 800 ? 'flex' : 'grid'), 'original responsive weekly grid');
        check(document.documentElement.scrollWidth <= innerWidth, 'no page overflow');
        check(getComputedStyle(root).fontFamily.includes('Inter') && getComputedStyle(root).backgroundColor==='rgb(244, 247, 251)', 'original typography and background');
        root.querySelector('[data-horarios-clear]').click();
        const make = (id, fields = {}) => ({id,periodo:'Grupo A',dia:2,inicio:'08:00',fim:'08:50',slot:'M1',disciplina:'Física I',codigo:'FIS001',turma:'01',sala:'301',professor:'Professor A',...fields});
        const ids = () => cards().map(c=>c.dataset.lessonId);
        const times = [make('a1'),make('a2',{inicio:'08:50',fim:'09:40',slot:'M2'}),make('a3',{inicio:'09:40',fim:'10:30',slot:'M3'}),make('a4',{inicio:'10:30',fim:'11:20',slot:'M4'})];
        const b=make('b',{disciplina:'Física II',codigo:'FIS002'});
        const c=make('c',{disciplina:'Física III',codigo:'FIS003',inicio:'08:50',fim:'09:40',slot:'M2'});
        const example=[times[2],c,times[0],b,times[1]];
        await change(example);
        check(ids().join()==='a1,a2,a3,b,c', 'requested example: consecutive Physics I cards stay together before Physics II and III');
        check(cards().length===5 && rows().length===5 && cards().every(card=>card.querySelector('h3') && !card.querySelector('.lesson')) && !root.querySelector('[data-horarios-group-summary]') && !root.querySelector('[data-horarios-block]'), 'every occurrence keeps an individual original card without new wrappers or counters');
        for(const size of [1,2,3,4]) {
            await change([...times.slice(0,size).reverse(),b,c]);
            check(ids().join()===[...times.slice(0,size).map(l=>l.id),'b','c'].join(), size+' same-subject time(s) preserve separate cards in chronological sequence');
        }
        const intermediate=make('middle',{disciplina:'Intermediária',codigo:'OTHER',inicio:'08:20',fim:'08:30'});
        for(const [field,value] of [['disciplina','Física IV'],['codigo','FIS004'],['turma','02'],['professor','Professor B'],['sala','302'],['periodo','Grupo B']]) {
            await change([times[0],{...times[1],[field]:value},intermediate]);
            check(ids().join()==='a1,middle,a2', 'different '+field+' cannot force separate sequences together across an intervening class');
        }
        const pm=make('pm',{inicio:'14:00',fim:'14:50',slot:'T1'});
        await change([pm,times[1],intermediate,times[0]]);
        check(ids().join()==='a1,a2,middle,pm', 'nonconsecutive afternoon time stays in normal chronological order rather than following its morning sequence');
        await change([times[0],times[2],intermediate]);
        check(ids().join()==='a1,middle,a3', 'missing intermediate time never forces spaced times together');
        const sevenDays=Array.from({length:7},(_,dia)=>example.map(l=>({...l,dia,id:l.id+'day'+dia}))).flat().reverse();
        const expectedDay=dia=>['a1','a2','a3','b','c'].map(id=>id+'day'+dia);
        const original=JSON.stringify(sevenDays);
        await change(sevenDays);
        check(ids().join()===Array.from({length:7},(_,dia)=>expectedDay(dia)).flat().join() && cards().length===35 && JSON.stringify(sevenDays)===original, 'one ordering rule handles every weekday and weekend without mutating or losing occurrences');
        for(const dia of [0,1,2,3,4,5,6]) {
            set('dia',String(dia));
            check(ids().join()===expectedDay(dia).join(), 'individual weekday filter preserves consecutive card order on day '+dia);
        }
        set('dia','');
        for(const query of ['FIS001','Professor A','301']) {
            set('q',query);
            const expected=Array.from({length:7},(_,dia)=>query==='FIS001'?expectedDay(dia).slice(0,3):expectedDay(dia)).flat();
            check(ids().join()===expected.join(), 'existing search preserves ordered individual cards for '+query);
        }
        set('q','');set('periodo','Grupo A');set('turno','M');
        check(ids().join()===Array.from({length:7},(_,dia)=>expectedDay(dia)).flat().join(), 'academic group and morning filters preserve ordered sequences');
        root.querySelector('[data-horarios-clear]').click();
        check(ids().join()===Array.from({length:7},(_,dia)=>expectedDay(dia)).flat().join(), 'clearing filters preserves the same sequence ordering');
        const officialSlots=[{slot:'M1',inicio:'07:00',fim:'07:50'},{slot:'M2',inicio:'07:50',fim:'08:40'},{slot:'M3',inicio:'08:50',fim:'09:40'},{slot:'M4',inicio:'09:40',fim:'10:30'}];
        testSnapshot.slots=officialSlots;
        const official=officialSlots.slice(1).map((slot,i)=>make('official'+i,slot));
        const duringBreak=make('break',{disciplina:'Outra disciplina',codigo:'OTHER',inicio:'08:45',fim:'09:35'});
        await change([official[2],duringBreak,b,official[0],official[1]]);
        check(ids().join()==='official0,official1,official2,b,break', 'official M2/M3/M4 sequence stays adjacent across its institutional break without a minute tolerance');
        await change([official[0],official[2],b,duringBreak]);
        check(ids().join()==='official0,b,break,official2', 'a missing official slot restores chronological placement of nonconsecutive times');
        await change([make('gap1',{slot:'M2'}),make('gap2',{inicio:'09:00',fim:'09:50',slot:'M3'}),make('between',{disciplina:'Outra disciplina',codigo:'OTHER',inicio:'08:55',fim:'09:45'})]);
        check(ids().join()==='gap1,between,gap2', 'a ten-minute gap outside the exact official slot definitions does not force a sequence');
        set('q','FIS001');set('dia','2'); await change(example);
        set('q','');
        await change([...example,times[3]]);
        check(ids().join()==='a1,a2,a3,a4,b,c' && control('dia').value==='2', 'automatic insertion extends the ordered sequence while keeping the day filter');
        await change(example.filter(l=>l.id!=='a2'));
        check(ids().join()==='a1,b,c,a3', 'automatic deletion separates newly nonconsecutive times without losing other cards');
        await change(example.map(l=>l.id==='a2'?{...l,inicio:'14:00',fim:'14:50',slot:'T1'}:l));
        check(ids().join()==='a1,b,c,a3,a2', 'automatic time change returns spaced cards to normal chronological order');
        await change(example);
        check(ids().join()==='a1,a2,a3,b,c', 'automatic restoration of consecutive times recomputes sequence order');
        for(const [field,value] of [['professor','Professor B'],['sala','302'],['codigo','FIS004'],['turma','02']]) {
            await change(example.map(l=>l.id==='a2'?{...l,[field]:value}:l));
            check(ids().join()==='a1,b,a2,c,a3', 'automatic '+field+' update recomputes separate chronological sequences');
        }
        await change([times[0],{...times[0],id:'identical'}]);
        check(cards().length===2 && new Set(ids()).size===2 && cards().every(c=>c.querySelector('[data-horarios-conflict]')), 'identical simultaneous occurrences retain separate cards and existing overlap notices');
        await change([times[0],times[1],{...times[0],id:'overlap',professor:'Professor B'}]);
        check(ids().join()==='a1,a2,overlap', 'an overlap warning does not interleave another teacher between valid consecutive same-teacher times');
        await change([make('date1',{data:'09/12/2026'}),make('date2',{inicio:'08:50',fim:'09:40',data:'16/12/2026'}),make('datedMiddle',{disciplina:'Outra disciplina',codigo:'OTHER',inicio:'08:20',fim:'09:10',data:'09/12/2026'})]);
        check(ids().join()==='date1,datedMiddle,date2', 'different explicit dates cannot form a consecutive sequence');
        set('dia',''); await change(sevenDays);
        const gridBefore=root.querySelector('.days');gridBefore.scrollLeft=80;const scroll=gridBefore.scrollLeft;
        await change(sevenDays.map(l=>({...l,observacoes:'Atualização'})));
        check(root.querySelector('.days').scrollLeft===scroll, 'ordering updates preserve horizontal scrolling');
        const validHtml=root.querySelector('[data-horarios-results]').innerHTML;
        testSnapshot.slots=[{slot:'M1',inicio:'invalid',fim:'09:00'}];testSnapshot.version+='invalid';await poll();
        check(root.querySelector('[data-horarios-results]').innerHTML===validHtml, 'invalid metadata preserves the last valid individual cards');
        testSnapshot.slots=officialSlots;await change(sevenDays);
        check(document.documentElement.scrollWidth<=innerWidth, 'individual cards keep the original responsive width');
        const categories=['1º período','1º período veteranos','2º período','3º período','4º período','5º período','6º período','7º período','8º período','Eletivas-DFT','Eletivas-DFAT','Eletivas-DEQ','Eletivas-DFNAE','Eng-1','Eng-2','Eng-3','Eng-4','Qui_Eng','Mat_Com','Geo_Oce_Bio'];
        testSnapshot.slots_por_periodo=Object.fromEntries(categories.map(name=>[name,officialSlots]));
        const multi=categories.flatMap((periodo,i)=>[
            make('multi'+i+'a',{periodo,...officialSlots[1]}),make('multi'+i+'b',{periodo,...officialSlots[2]}),
            make('multi'+i+'other',{periodo,disciplina:'Outra disciplina',codigo:'OUTRO',inicio:'08:00',fim:'08:50'})
        ]);
        root.querySelector('[data-horarios-clear]').click();await change(multi);
        check(cards().length===60 && new Set(ids()).size===60 && [...control('periodo').options].slice(1).map(o=>o.value).join()===categories.join(), 'all requested categories populate the existing filter with unique individual occurrences');
        for(const [i,category] of categories.entries()){
            set('periodo',category);
            check(ids().join()==='multi'+i+'a,multi'+i+'b,multi'+i+'other', 'unchanged ordering applies to category '+category);
        }
        set('periodo','Eng-1');set('q','FIS001');control('q').focus();
        await change([...multi,make('newEngTime',{periodo:'Eng-1',...officialSlots[3]})]);
        check(ids().join()==='multi13a,multi13b,newEngTime' && control('periodo').value==='Eng-1' && control('q').value==='FIS001' && document.activeElement===control('q'), 'automatic updates extend a new category sequence while preserving filters and focus');
        testSnapshot.slots_por_periodo.EngCustom=[{slot:'M2',inicio:'09:00',fim:'09:50'},{slot:'M3',inicio:'10:00',fim:'10:50'}];
        const custom=testSnapshot.slots_por_periodo.EngCustom;
        set('periodo','');set('q','');
        await change([make('customA',{periodo:'EngCustom',...custom[0]}),make('customB',{periodo:'EngCustom',...custom[1]}),make('customOther',{periodo:'EngCustom',disciplina:'Outra disciplina',codigo:'OUTRO',inicio:'09:30',fim:'10:20'})]);
        check(ids().join()==='customA,customB,customOther', 'source-defined time sequences are scoped to their category without changing the ordering rule');
        const beforeInvalid=root.querySelector('[data-horarios-results]').innerHTML;
        testSnapshot.slots_por_periodo.EngCustom=[{slot:'M2',inicio:'invalid',fim:'09:50'}];testSnapshot.version+='bad';await poll();
        check(root.querySelector('[data-horarios-results]').innerHTML===beforeInvalid, 'one invalid category time definition cannot overwrite valid browser data');
        parent.postMessage({suite:'horarios',result:'PASS',width:innerWidth,checks}, '*');
    } catch (error) {
        parent.postMessage({suite:'horarios',result:'FAIL',width:innerWidth,error:error.message,checks}, '*');
    }
}, 50);
}
