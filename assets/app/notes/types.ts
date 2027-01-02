export interface NoteTask { id: number; title: string; team: boolean; done: boolean }
export interface NoteFile { id: number; name: string; mime: string; size: number }
export interface NoteRef { id: number; title: string }
/** with: shared individually; left: days remaining in the bin */
export interface NoteItem { id: number; title: string; owner: number; mine: boolean; all: boolean; with: number[]; shared: boolean; pinned: boolean; version: number; updatedAt: string; updatedBy: number | null; updatedByName: string | null; editing: { id: number; name: string } | null; preview?: string; body?: string; tasks?: NoteTask[]; files?: NoteFile[]; /** notes that link to this one */ links?: NoteRef[]; left?: number }
