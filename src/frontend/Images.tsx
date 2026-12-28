import {useEffect, useRef, useState} from 'react'
import {ImagePlus, X} from 'lucide-react'
import {picture} from './api'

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
  return <div className="upload">
    <input ref={input} hidden type="file" aria-label={label} multiple accept="image/jpeg,image/png,image/webp" onChange={e=>{
      state.add(Array.from(e.target.files || []),ids.length)
      e.target.value=''
    }}/>
    <div className="row">
      <button className="attach" type="button" disabled={state.loading || ids.length+state.files.length>=6} onClick={()=>input.current?.click()}><ImagePlus/>{state.loading?'Подготовка…':'Прикрепить изображения'}</button>
      <small>JPEG, PNG, WebP</small>
    </div>
    {(state.files.length+ids.length)>0 && <div className="gallery">
      {ids.map(id=><div key={id}><img alt="Вложение" src={picture(board,id)}/><button type="button" title="Убрать изображение" onClick={()=>keep?.(ids.filter(i=>i!==id))}><X/></button></div>)}
      {state.files.map((file,i)=><div key={i}><Thumbnail file={file}/><button type="button" title="Убрать изображение" onClick={()=>{state.setFiles(state.files.filter(f=>f!==file));state.setError('')}}><X/></button></div>)}
    </div>}
    {state.error && <div className="error">{state.error}</div>}
  </div>
}

export function Gallery({board,ids}:{board:number;ids:number[]}) {
  const ref = useRef<HTMLDialogElement>(null)
  const [selected,setSelected] = useState(0)
  if (!ids.length) return null
  return <div className="gallery">
    {ids.map((id,i)=><button type="button" key={id} onClick={()=>{setSelected(id);ref.current?.showModal()}}>
      <img alt={'Изображение '+(i+1)} src={picture(board,id)} loading="lazy"/>
    </button>)}
    <dialog ref={ref} className="lightbox" aria-label="Просмотр изображения" onCancel={e=>e.stopPropagation()} onClick={e=>{e.stopPropagation();ref.current?.close()}}>
      <button className="icon" title="Закрыть изображение"><X/></button>
      {selected>0 && <img alt="Увеличенное изображение" src={picture(board,selected)}/>}
    </dialog>
  </div>
}
