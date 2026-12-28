import {useState, useMemo, type CSSProperties} from 'react'
import {DndContext, DragOverlay, MouseSensor, TouchSensor, closestCenter, pointerWithin, useDraggable, useDroppable, useSensor, useSensors, type DragEndEvent} from '@dnd-kit/core'
import {SortableContext, horizontalListSortingStrategy, useSortable} from '@dnd-kit/sortable'
import {CSS} from '@dnd-kit/utilities'
import {CalendarDays, ChevronLeft, ChevronRight, Ellipsis, GripVertical, MessageSquare, Plus, Paperclip} from 'lucide-react'
import {dateText, day, picture, type Board, type DialogState, type Lane, type Task} from './api'
import {Avatar} from './ui'
import {TaskTags} from './Tags'
import {useGallery} from './Images'

type Props = {
  board:Board; tasks:Task[]; show:(modal:DialogState)=>void; mode:string
  move:(card:Task,lane:number,before:number|null)=>void
  moveLane:(lane:number,target:number)=>void
}
type Context = Props & {editable:boolean; counts:Map<number,number>}

function Meta({ctx,task}:{ctx:Context;task:Task}) {
  const total = useGallery().items.get(task.id)?.length || 0
  const count = ctx.counts.get(task.id)
  const person = ctx.board.members.find(p=>p.id===task.assignee)
  const overdue = task.due && task.due<day(new Date()) && ctx.board.lanes.find(l=>l.id===task.lane)?.color!=='green'
  if (!person && !count && !task.due && !total) return null
  return <div className="meta">
    {task.due && <span className={overdue?'late':''}><CalendarDays/>{dateText(task.due)}</span>}
    {count && <span><MessageSquare/>{count}</span>}
    {total>0 && <span title="Изображения в галерее"><Paperclip/>{total}</span>}
    {person && <Avatar person={person} size={26}/>}
  </div>
}
function CardBody({ctx,task}:{ctx:Context;task:Task}) {
  const gallery = useGallery()
  return <>
    {task.images.length>0 && <button className="task-art" title={'Открыть галерею — '+task.title}
      onClick={e=>{e.stopPropagation();gallery.open(task.id,task.images[0])}}>
      <img alt="" loading="lazy" draggable="false" src={picture(ctx.board.id,task.images[0])}/>
    </button>}
    <TaskTags tags={ctx.board.tags} ids={task.tags}/>
    <button className="card-title">{task.title}</button>
    {task.description && <p>{task.description}</p>}
    <Meta ctx={ctx} task={task}/>
  </>
}
function Card({ctx,task}:{ctx:Context;task:Task}) {
  const {setNodeRef,listeners,attributes,isDragging} = useDraggable({id:task.id,disabled:!ctx.editable})
  const drop = useDroppable({id:'c'+task.id,disabled:!ctx.editable})
  return <div ref={drop.setNodeRef} className={'card-slot'+(drop.isOver&&!isDragging?' drop':'')}>
    <article ref={setNodeRef} aria-describedby={ctx.editable?attributes['aria-describedby']:undefined} {...listeners}
      className={'card'+(isDragging?' dragging':'')} onClick={()=>ctx.show({kind:'card',card:task})}>
      <CardBody ctx={ctx} task={task}/>
    </article>
  </div>
}
function Column({ctx,lane}:{ctx:Context;lane:Lane}) {
  const movable = ctx.editable && ctx.board.lanes.length>1
  const {setNodeRef,setActivatorNodeRef,activeIndex,isOver,isDragging,transform,transition,listeners} = useSortable({
    id:'l'+lane.id, disabled:{draggable:!movable,droppable:!ctx.editable}
  })
  const group = ctx.tasks.filter(t=>t.lane===lane.id)
  const add = ()=>ctx.show({kind:'card',lane})
  const settings = ()=>ctx.show({kind:'lane',lane})
  const style = {transform:CSS.Translate.toString(transform && {...transform,y:0}),transition}
  return <section ref={setNodeRef} style={style} aria-label={lane.name}
    className={'lane'+(isOver && activeIndex<0?' over':'')+(isDragging?' moving-lane':'')}>
    <div className="lane-head">
      <div className={'lane-heading'+(movable?' movable':'')} ref={setActivatorNodeRef} {...listeners}>
        <span className={'dot '+lane.color}/>
        <h3 title={lane.name}>{lane.name}</h3><span className="count">{group.length}</span>
        {movable && <button className="grip" title={'Переместить столбец — '+lane.name} onClick={settings}><GripVertical/></button>}
      </div>
      {ctx.editable && <div className="row end">
        <button className="icon" title={'Добавить задачу — '+lane.name} onClick={add}><Plus/></button>
        <button className="icon" title={'Настройки столбца — '+lane.name} onClick={settings}><Ellipsis/></button>
      </div>}
    </div>
    {group.map(task=><Card ctx={ctx} task={task} key={task.id}/>)}
    {ctx.editable && <button className="add-task" onClick={add}><Plus/>Добавить задачу</button>}
  </section>
}
function Kanban({ctx}:{ctx:Context}) {
  const [active,setActive] = useState<Task>()
  const sensors = useSensors(useSensor(MouseSensor,{activationConstraint:{distance:6}}),
    useSensor(TouchSensor,{activationConstraint:{delay:230,tolerance:7}}))
  const {board,show,move,moveLane,editable} = ctx
  const laneIds = useMemo(()=>board.lanes.map(l=>'l'+l.id),[board.lanes])
  function end(e:DragEndEvent) {
    setActive(undefined)
    if (!e.over) return
    const to = String(e.over.id)
    if (typeof e.active.id==='string') {
      if (e.active.id!==to && laneIds.includes(to)) moveLane(Number(e.active.id.slice(1)),Number(to.slice(1)))
      return
    }
    if (!active) return
    const target = board.cards.find(c=>to==='c'+c.id)
    if (target?.id===active.id) return
    const lane = target?.lane ?? Number(to.slice(1))
    let before = target?.id ?? null
    if (target && e.active.rect.current.translated) {
      const r = e.over.rect
      const pointer = (e.activatorEvent as MouseEvent).clientY ?? (e.activatorEvent as TouchEvent).touches[0].clientY
      if (pointer+e.delta.y > r.top+r.height/2) {
        const group = board.cards.filter(c=>c.lane===lane && c.id!==active.id)
        before = group[group.findIndex(c=>c.id===target.id)+1]?.id ?? null
      }
    }
    move(active,lane,before)
  }
  return <DndContext sensors={sensors} collisionDetection={args=>{
    if (typeof args.active.id==='string') {
      return closestCenter({...args,droppableContainers:args.droppableContainers.filter(c=>String(c.id).startsWith('l'))})
    }
    const hits=pointerWithin(args)
    const card=hits.find(h=>String(h.id).startsWith('c'))
    return card?[card]:hits
  }} onDragStart={e=>setActive(board.cards.find(c=>c.id===e.active.id))} onDragCancel={()=>setActive(undefined)} onDragEnd={end}>
    <div className="columns" style={{'--lanes':Math.min(4,board.lanes.length || 1)} as CSSProperties}>
      <SortableContext items={laneIds} strategy={horizontalListSortingStrategy}>
        {board.lanes.map(l=><Column ctx={ctx} lane={l} key={l.id}/>)}
      </SortableContext>
      {editable && <button className="add-lane soft" onClick={()=>show({kind:'lane'})}><Plus/>Добавить столбец</button>}
    </div>
    <DragOverlay dropAnimation={null}>{active && <div className="card floating"><CardBody ctx={ctx} task={active}/></div>}</DragOverlay>
  </DndContext>
}

function Calendar({ctx}:{ctx:Context}) {
  const [month,setMonth] = useState(()=>new Date())
  const d = (date:number,offset=0)=>new Date(month.getFullYear(),month.getMonth()+offset,date)
  const start = (d(1).getDay()+6)%7
  const days = Array.from({length:Math.ceil((start+d(0,1).getDate())/7)*7},(_,i)=>d(i+1-start))
  return <div className="calendar">
    <div className="row">
      <button className="icon" title="Предыдущий месяц" onClick={()=>setMonth(d(1,-1))}><ChevronLeft/></button>
      <h3>{month.toLocaleDateString('ru',{month:'long',year:'numeric'})}</h3>
      <button className="icon" title="Следующий месяц" onClick={()=>setMonth(d(1,1))}><ChevronRight/></button>
      <button className="soft end" onClick={()=>setMonth(new Date())}>Сегодня</button>
    </div>
    <div className="calendar-body">
      {['Пн','Вт','Ср','Чт','Пт','Сб','Вс'].map(x=><strong key={x}>{x}</strong>)}
      {days.map(date=><div key={day(date)} className={date.getMonth()!==month.getMonth()?'outside':''}>
        <button className={'day '+(day(new Date())===day(date)?'today':'')} disabled={!ctx.editable || !ctx.board.lanes.length}
          title="Добавить задачу на эту дату" onClick={()=>ctx.show({kind:'card',due:day(date)})}>{date.getDate()}</button>
        {ctx.tasks.filter(c=>c.due===day(date)).map(c=>{
          const tags=ctx.board.tags.filter(tag=>c.tags.includes(tag.id))
          return <button key={c.id} className="event" title={[c.title,...tags.map(t=>t.name)].join(' · ')} onClick={()=>ctx.show({kind:'card',card:c})}>
            {tags.slice(0,3).map(t=><span key={t.id} className="tag-dot" style={{background:t.color}}/>)}{c.title}
          </button>
        })}
      </div>)}
    </div>
    <small>Задач без срока · {ctx.tasks.filter(c=>!c.due).length}</small>
  </div>
}
export function Views(props:Props) {
  const {board,tasks,show,mode} = props
  const counts=useMemo(()=>{
    const map=new Map<number,number>()
    for(const c of board.comments) map.set(c.card,(map.get(c.card)||0)+1)
    return map
  },[board.comments])
  const ctx = {...props,counts,editable:board.role==='editor'}
  if (mode==='Календарь') return <Calendar ctx={ctx}/>
  if (mode==='Список') return <div className="list">
    {board.lanes.map(l=><section key={l.id}>
      <h3><span className={'dot '+l.color}/>{l.name}{ctx.editable && <button className="icon" title="Добавить задачу" onClick={()=>show({kind:'card',lane:l})}><Plus/></button>}</h3>
      {tasks.filter(t=>t.lane===l.id).map(t=><button key={t.id} className="list-task" onClick={()=>show({kind:'card',card:t})}>
        <span className="grow">{t.title}</span><TaskTags tags={board.tags} ids={t.tags}/><Meta ctx={ctx} task={t}/>
      </button>)}
    </section>)}
  </div>
  return <Kanban ctx={ctx}/>
}
