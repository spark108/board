import {createContext, useContext, useEffect, useMemo, useRef, useState, type DragEvent as ReactDragEvent, type ReactNode} from 'react'
import {ChevronLeft, ChevronRight, ImagePlus, X} from 'lucide-react'
import {picture, type Board} from './api'

const MB = 1024*1024
export function withImages(payload:object,files:File[]) {
  if (!files.length) return payload
  const body = new FormData()
  body.set('payload', JSON.stringify({...payload,fileCount:files.length}))
  for (const file of files) body.append('pictures[]',file)
  return body
}

async function prepare(file:File):Promise<File> {
  if (!['image/jpeg','image/webp','image/png'].includes(file.type)) throw Error('Поддерживаются JPEG, PNG и WebP.')
  if (file.size>30*MB) throw Error('Выберите исходное изображение до 30 МБ.')
  const bitmap=await createImageBitmap(file).catch(()=>{throw Error('Не удалось открыть изображение.')})
  try {
    const {width,height}=bitmap
    if (file.size<=2*MB && Math.max(width,height)<=4096) return file
    const canvas=document.createElement('canvas')
    for (const limit of [2400,1600,1000]) {
      const ratio=Math.min(1,limit/Math.max(width,height))
      canvas.width=Math.max(1,Math.round(width*ratio))
      canvas.height=Math.max(1,Math.round(height*ratio))
      canvas.getContext('2d')!.drawImage(bitmap,0,0,canvas.width,canvas.height)
      const blob=await new Promise<Blob|null>(resolve=>canvas.toBlob(resolve,'image/webp',.88))
      if (blob && blob.size<=2*MB) return new File([blob],'image.webp',{type:blob.type})
    }
    throw Error('Не удалось сжать файл до 2 МБ.')
  } finally {bitmap.close()}
}

export function usePictures() {
  const [files,setFiles] = useState<File[]>([])
  const [loading,setLoading] = useState(false)
  const [error,setError] = useState('')
  async function add(selected:File[], count:number) {
    if (!selected.length || loading) return
    setError('');setLoading(true)
    try {
      if (count+files.length+selected.length>6) throw Error('Можно прикрепить до шести изображений.')
      const next = [...files]
      for (const file of selected) next.push(await prepare(file))
      if (next.reduce((n,f)=>n+f.size,0)>6*MB) throw Error('Суммарный размер загрузки не должен превышать 6 МБ.')
      setFiles(next)
    } catch (e) {setError((e as Error).message)}
    finally {setLoading(false)}
  }
  return {files,setFiles,loading,error,setError,add}
}

function hasFiles(transfer:DataTransfer|null) {
  return transfer?.types.includes('Files') || !!transfer?.files.length
}

// Keep a missed drop from opening the file in place of the unsaved task.
export function useTaskDropGuard() {
  useEffect(()=>{
    function guard(e:DragEvent) {
      if (e.defaultPrevented || !hasFiles(e.dataTransfer)) return
      e.preventDefault()
      if (e.dataTransfer) e.dataTransfer.dropEffect='none'
    }
    window.addEventListener('dragover',guard)
    window.addEventListener('drop',guard)
    return ()=>{
      window.removeEventListener('dragover',guard)
      window.removeEventListener('drop',guard)
    }
  },[])
}

export function useImageDrop(state:ReturnType<typeof usePictures>, count=0) {
  const [active,setActive]=useState(false)
  function drag(e:ReactDragEvent<HTMLElement>) {
    if (!hasFiles(e.dataTransfer)) return
    e.preventDefault()
    const enabled=!state.loading && !e.currentTarget.closest('fieldset:disabled')
    e.dataTransfer.dropEffect=enabled?'copy':'none'
    setActive(enabled)
  }
  return {
    'data-file-over':active || undefined,
    onDragEnter:drag,
    onDragOver:drag,
    onDragLeave(e:ReactDragEvent<HTMLElement>) {
      if (e.relatedTarget instanceof Node && e.currentTarget.contains(e.relatedTarget)) return
      setActive(false)
    },
    onDrop(e:ReactDragEvent<HTMLElement>) {
      setActive(false)
      if (!hasFiles(e.dataTransfer)) return
      e.preventDefault()
      if (!e.currentTarget.closest('fieldset:disabled')) void state.add(Array.from(e.dataTransfer.files),count)
    }
  }
}

function Thumbnail({file}:{file:File}) {
  const [src,setSrc]=useState('')
  useEffect(()=>{
    const url=URL.createObjectURL(file)
    setSrc(url)
    return ()=>URL.revokeObjectURL(url)
  },[file])
  return src?<img src={src} alt={file.name}/>:null
}

export function Upload({state,board,ids=[],keep,label}:{state:ReturnType<typeof usePictures>;board:number;ids?:number[];keep?:(ids:number[])=>void;label:string}) {
  const input = useRef<HTMLInputElement>(null)
  const drop = useImageDrop(state,ids.length)
  return <div className="upload" {...drop}>
    <input ref={input} hidden type="file" aria-label={label} multiple accept="image/jpeg,image/png,image/webp" onChange={e=>{
      state.add(Array.from(e.target.files || []),ids.length)
      e.target.value=''
    }}/>
    <button className="attach" type="button" aria-label="Прикрепить изображения" disabled={state.loading || ids.length+state.files.length>=6} onClick={()=>input.current?.click()}>
      <ImagePlus/>
      <span className="grow">{state.loading?'Подготовка…':drop['data-file-over']?'Отпустите, чтобы прикрепить':<>Прикрепить изображения<span className="drop-hint"> · Перетащите файлы сюда</span></>}</span>
      <small>JPEG, PNG, WebP</small>
    </button>
    {(state.files.length+ids.length)>0 && <div className="gallery">
      {ids.map(id=><div key={id}><img alt="Вложение" src={picture(board,id)}/><button type="button" title="Убрать изображение" onClick={()=>keep?.(ids.filter(i=>i!==id))}><X/></button></div>)}
      {state.files.map((file,i)=><div key={i}><Thumbnail file={file}/><button type="button" title="Убрать изображение" onClick={()=>{state.setFiles(state.files.filter(f=>f!==file));state.setError('')}}><X/></button></div>)}
    </div>}
    {state.error && <div className="error" role="alert">{state.error}</div>}
  </div>
}

type Slide = {id:number; title:string; text:string}
type Collection = {items:Map<number,Slide[]>; open:(card:number,id:number)=>void}
const GalleryContext = createContext<Collection>({items:new Map(),open:()=>{}})
export const useGallery = () => useContext(GalleryContext)

export function GalleryProvider({board,children}:{board:Board|null; children:ReactNode}) {
  const [selection,setSelection] = useState<{card:number;id:number}>()
  const collection=useMemo<Collection>(()=>{
    const items=new Map<number,Slide[]>()
    // Keep task attachments first, then each comment's images in discussion order.
    for (const card of board?.cards ?? []) {
      items.set(card.id,card.images.map(id=>({id,title:card.title,text:card.description})))
    }
    for (const note of board?.comments ?? []) {
      const slides=items.get(note.card)
      for (const id of note.images) slides?.push({id,title:'Комментарий · '+note.name,text:note.body})
    }
    return {items,open:(card,id)=>setSelection({card,id})}
  },[board])
  const slides = selection && collection.items.get(selection.card)
  const index = slides?.findIndex(item=>item.id===selection?.id) ?? -1
  useEffect(()=>{
    if(index<0) setSelection(undefined)
  },[index])
  return <GalleryContext.Provider value={collection}>
    {children}
    {selection && slides && index>=0 && board && <Viewer board={board.id} slides={slides} index={index}
      select={id=>collection.open(selection.card,id)} close={()=>setSelection(undefined)}/>}
  </GalleryContext.Provider>
}

function Viewer({board,slides,index,select,close}:{board:number;slides:Slide[];index:number;select:(id:number)=>void;close:()=>void}) {
  const dialog=useRef<HTMLDialogElement>(null)
  const startX=useRef(0)
  const active=slides[index]
  const hasMore=slides.length>1
  function step(delta:number) {
    select(slides[(index+delta+slides.length)%slides.length].id)
  }
  useEffect(()=>{
    const el=dialog.current!
    el.showModal()
    return ()=>el.close()
  },[])
  useEffect(()=>{
    dialog.current?.querySelector('[aria-current=true]')?.scrollIntoView({block:'nearest',inline:'center'})
  },[index])
  return <dialog className="lightbox" ref={dialog} aria-label="Галерея задачи" onCancel={close}
    onKeyDown={e=>{
      if(e.key==='ArrowRight' || e.key==='ArrowLeft') {
        e.preventDefault()
        step(e.key==='ArrowRight'?1:-1)
      }
    }}>
    <div className="viewer-head"><span aria-live="polite">{index+1} из {slides.length}</span>
      <button className="icon" title="Закрыть галерею" onClick={close}><X/></button></div>
    <div className="viewer-stage" onClick={e=>{if(e.target===e.currentTarget) close()}}
      onTouchStart={e=>{startX.current=e.touches[0].clientX}}
      onTouchEnd={e=>{
        const dx=e.changedTouches[0].clientX-startX.current
        if(Math.abs(dx)>55) step(dx<0?1:-1)
      }}>
      {hasMore && <button className="previous" title="Предыдущее изображение" onClick={()=>step(-1)}><ChevronLeft/></button>}
      <img key={active.id} src={picture(board,active.id)} alt={active.text || active.title}/>
      {hasMore && <button className="next" title="Следующее изображение" onClick={()=>step(1)}><ChevronRight/></button>}
    </div>
    <div className="caption" key={active.id} aria-live="polite">
      <strong>{active.title}</strong>
      {active.text && <p>{active.text}</p>}
    </div>
    {hasMore && <div className="filmstrip">
      {slides.map((slide,i)=><button type="button" key={slide.id} aria-current={i===index} onClick={()=>select(slide.id)}>
        <img alt={'Изображение '+(i+1)} src={picture(board,slide.id)} loading="lazy"/>
      </button>)}
    </div>}
  </dialog>
}

export function Gallery({board,card,ids}:{board:number;card:number;ids?:number[]}) {
  const gallery=useGallery()
  const images=ids ?? gallery.items.get(card)?.map(item=>item.id) ?? []
  if (!images.length) return null
  return <div>
    {!ids && <h3>Галерея · {images.length}</h3>}
    <div className="gallery previews">
      {images.map((id,i)=><button type="button" key={id} onClick={()=>gallery.open(card,id)}>
        <img alt={'Изображение '+(i+1)} src={picture(board,id)} loading="lazy"/>
      </button>)}
    </div>
  </div>
}
