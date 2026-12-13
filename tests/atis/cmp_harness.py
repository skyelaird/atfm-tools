import json,re,sys
def load(f):
    s=open(f).read(); dec=json.JSONDecoder(); i=0; L=[]
    while i<len(s):
        while i<len(s) and s[i].isspace(): i+=1
        if i>=len(s): break
        o,i=dec.raw_decode(s,i); L.append(o)
    return L
ref=load(sys.argv[1]); ext=load(sys.argv[2])
vn=lambda x: re.sub(r'\s+',' ',re.sub(r'\.(\s*\.)+','.',(x or '').replace('[','').replace(']',''))).strip()
tn=lambda x: re.sub(r'\s+',' ',(x or '').replace('[','(').replace(']',')')).strip()
tx=sum(tn(a['text'])==tn(b['text']) for a,b in zip(ref,ext))
vx=sum(vn(a['voice'])==vn(b['voice']) for a,b in zip(ref,ext))
print(f"text {tx}/{len(ref)} voice {vx}/{len(ref)}")
n=0
for a,b in zip(ref,ext):
    if vn(a['voice'])!=vn(b['voice']) and n<3:
        n+=1; print('METAR',a['metar']); print(' IN :',vn(a['voice'])); print(' EXT:',vn(b['voice']))
for a,b in zip(ref,ext):
    if tn(a['text'])!=tn(b['text']):
        print('METAR',a['metar']); print(' IN :',a['text']); print(' EXT:',b['text']); break
