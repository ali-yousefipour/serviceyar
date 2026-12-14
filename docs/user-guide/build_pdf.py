"""Build the illustrated PDF from guide.json, including a logical Unicode search layer."""
from pathlib import Path
import json
import hashlib
import tempfile
from fontTools.ttLib import TTFont as Font
from reportlab.pdfgen import canvas
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.utils import ImageReader
import arabic_reshaper
from bidi.algorithm import get_display
from PIL import Image
import fitz

ROOT = Path(__file__).resolve().parents[2]
DATA = json.loads((ROOT / 'docs/user-guide/guide.json').read_text(encoding='utf-8'))
OUT = ROOT / 'frontend/assets/serviceyar-guide.pdf'

with tempfile.TemporaryDirectory() as temp:
    font = Font(ROOT / 'frontend/assets/Vazirmatn-Regular.woff2')
    font.flavor = None
    font.save(Path(temp) / 'guide.ttf')
    pdfmetrics.registerFont(TTFont('PersianGuide', str(Path(temp) / 'guide.ttf')))
    c = canvas.Canvas(str(OUT), pagesize=(595,842), invariant=1)
    c.setTitle('راهنمای سامانه سرویس‌یار')
    c.setAuthor('ServiceYar')
    def persian_digits(value):
        return str(value).translate(str.maketrans('0123456789','۰۱۲۳۴۵۶۷۸۹'))
    def line(value,y,size=11):
        c.setFont('PersianGuide',size)
        c.drawRightString(552,y,get_display(arabic_reshaper.reshape(value)))
    def block(value,y):
        current=''
        for word in value.split():
            candidate=(current+' '+word).strip()
            if pdfmetrics.stringWidth(get_display(arabic_reshaper.reshape(candidate)),'PersianGuide',11)>508:
                line(current,y);y-=20;current=word
            else:current=candidate
        if current:line(current,y);y-=20
        return y
    for i,chapter in enumerate(DATA['chapters'],1):
        c.bookmarkPage(chapter['id']);c.addOutlineEntry(chapter['title'],chapter['id'],0)
        c.setFillColorRGB(.02,.30,.21);c.rect(0,746,595,96,fill=1,stroke=0)
        c.setFillColorRGB(1,1,1);line(chapter['title'],795,17)
        line('سرویس‌یار | '+chapter['group']+' | '+DATA['date'],768,9)
        c.setFillColorRGB(.08,.20,.16);y=718
        y=block(chapter['summary'],y)-8
        c.setFillColorRGB(.14,.37,.29)
        y=block('مسیر دسترسی: '+chapter['path'],y)-12
        c.setFillColorRGB(.08,.20,.16)
        for n,step in enumerate(chapter['steps'],1):y=block(persian_digits(n)+'. '+step,y)-6
        if chapter['note']:
            y=block('نکته کاربردی: '+chapter['note'],y)-12
        if chapter['image']:
            image=ROOT/'frontend/guide'/chapter['image']
            with Image.open(image) as im:w,h=im.size
            width=508;height=width*h/w;limit=min(340,y-88)
            if limit<100:raise ValueError('Insufficient image space: '+chapter['id'])
            if height>limit:height=limit;width=height*w/h
            c.drawImage(ImageReader(str(image)),(595-width)/2,y-height,width,height);y-=height+16
            line(chapter['imageCaption'],y,8);y-=16
        if y<50:raise ValueError('Page overflow: '+chapter['id'])
        line('راهنمای کار با سامانه سرویس‌یار | صفحه '+persian_digits(i),30,8)
        # Like an OCR layer: normal Unicode remains searchable in Persian PDF viewers.
        logical=c.beginText(44,735);logical.setFont('PersianGuide',8);logical.setTextRenderMode(3)
        for value in [chapter['title'],chapter['summary'],chapter['path'],*chapter['steps'],chapter['note']]:
            words=value.split();current=''
            for word in words:
                if len(current)+len(word)>95:
                    logical.textLine(get_display(current));logical.textLine(current);current=''
                current=(current+' '+word).strip()
            if current:logical.textLine(get_display(current));logical.textLine(current)
        c.drawText(logical);c.showPage()
    c.save()
doc=fitz.open(OUT)
assert len(doc)==len(DATA['chapters'])
assert any(p.search_for('اقساط') for p in doc), 'Persian PDF search layer missing'
sources=['docs/user-guide/guide.json','docs/user-guide/build_pdf.py','frontend/assets/Vazirmatn-Regular.woff2']
sources+=sorted({'frontend/guide/'+c['image'] for c in DATA['chapters'] if c['image']})
def digest(p):
    raw=(ROOT/p).read_bytes()
    if Path(p).suffix in {'.json','.py','.js','.cjs','.css'}:raw=raw.replace(b'\r\n',b'\n')
    return hashlib.sha256(raw).hexdigest()
proof={'sources':{p:digest(p) for p in sources},'pdf':digest('frontend/assets/serviceyar-guide.pdf')}
(ROOT/'docs/user-guide/pdf-manifest.json').write_text(json.dumps(proof,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print('Built and checked searchable PDF:',len(doc),'pages')
