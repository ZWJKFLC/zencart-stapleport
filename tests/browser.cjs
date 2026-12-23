const assert = require('node:assert/strict')
const path = require('node:path')
const {chromium} = require('playwright-core')

async function run() {
  const browser = await chromium.launch({executablePath:process.env.BROWSER_BIN, headless:true})
  try {
    const context = await browser.newContext()
    const page = await context.newPage()
    page.setDefaultTimeout(4000)
    const checkout = path.resolve(__dirname, '../includes/stapleport/public/checkout.html')
    const invoice = {
      id:'test0001', amount:'1.00', address:'0x'+'2'.repeat(40), chainId:78756, symbol:'USDSP',
      token:'0x'+'0'.repeat(40), expiresAt:Date.now()+300000
    }
    let state='pending'
    const errors=[]
    page.on('pageerror',error=>errors.push(error))
    await page.addInitScript(()=>{
      window.copies=[]
      Object.defineProperty(navigator,'clipboard',{value:{writeText:value=>window.copies.push(value)}})
    })
    let back='/shop'
    const serve=async route=>{
      const url=new URL(route.request().url())
      if (url.origin!=='https://shop.example') return route.abort()
      if (route.request().isNavigationRequest()) return route.fulfill({path:checkout,contentType:'text/html'})
      if (!url.searchParams.has('sp_status') || state==='error') return route.fulfill({status:409})
      await route.fulfill({json:{state,back,rate:'USD',invoice:{...invoice,address:state==='pending'?invoice.address:null}}})
    }
    await page.route('**/*',serve)
    const hidden=async()=>{
      assert.equal(await page.locator('#active').isVisible(),false)
      assert.equal(await page.locator('#address').textContent(),'')
      assert.equal(await page.locator('#scan').getAttribute('href'),null)
      assert.equal(await page.locator('#qr').getAttribute('src'),null)
    }
    await page.goto('https://shop.example/?sp_order=1&sp_checkout='+'f'.repeat(48))
    await page.locator('#copy').click()
    await page.locator('#active').waitFor()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='confirming'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('confirmation'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='test_paid'
    await page.reload()
    await page.locator('#done').waitFor()
    await hidden()
    state='pending'
    await page.reload()
    await page.locator('#active').waitFor()
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')))
    await hidden()
    await page.reload()
    await page.locator('#active').waitFor()
    state='error'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('unavailable'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[])
    state='pending'
    const url=page.url()
    const marker='collect:sent:'+invoice.id
    async function start(target,scenario){
      await target.goto(url)
      await target.evaluate(mode=>{
        const account='0x'+'1'.repeat(40)
        window.sent=0
        let reads=0, chains=0
        window.ethereum={request:async({method})=>{
          if (method==='eth_requestAccounts') return [account]
          if (method==='eth_accounts') return [++reads===2 && mode==='account'?'0x'+'3'.repeat(40):account]
          if (method==='eth_chainId') return ++chains===2 && mode==='chain'?'0x38':'0x133a4'
          if (method==='eth_sendTransaction') {
            window.sent++
            if (mode==='timeout') throw Error('Unknown broadcast')
            if (mode==='reject') throw {code:4001}
            if (mode==='rejectedWithHash') throw {code:4001,transactionHash:'0x'+'b'.repeat(64)}
            if (mode==='wait') await new Promise(resolve=>{window.release=resolve})
            return '0x'+'a'.repeat(64)
          }
          throw Error(method)
        }}
      },scenario)
      await target.locator('#connect').click()
      await target.locator('#send').waitFor()
    }
    for (const scenario of ['chain','account','reject']) {
      await start(page,scenario)
      await page.locator('#send').click()
      await page.locator('#send').waitFor()
      assert.equal(await page.evaluate(()=>window.sent),scenario==='reject'?1:0)
      assert.equal(await page.evaluate(k=>localStorage.getItem(k),marker),null)
    }
    await start(page,'timeout')
    await page.locator('#send').click()
    await page.waitForFunction(()=>window.sent===1)
    await page.reload()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('Do not resend'))
    await hidden()
    assert.equal(await page.evaluate(k=>localStorage.getItem(k),marker),'waiting')
    invoice.id='unknown'
    await start(page,'rejectedWithHash')
    await page.locator('#send').click()
    await page.waitForFunction(()=>window.sent===1)
    await page.reload()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('Do not resend'))
    await hidden()
    assert.equal(await page.evaluate(()=>localStorage.getItem('collect:sent:unknown')),'waiting')
    invoice.id='test0002'
    await start(page,'success')
    state='test_paid'
    await page.locator('#send').click()
    await page.locator('#done').waitFor()
    assert.equal(await page.evaluate(()=>window.sent),0)
    state='pending'
    invoice.id='test0003'
    const tab=await context.newPage()
    await tab.route('**/*',serve)
    await start(tab,'wait')
    await start(page,'wait')
    await Promise.all([page,tab].map(target=>target.evaluate(()=>document.getElementById('send').click())))
    await page.waitForFunction(()=>!!localStorage.getItem('collect:sent:test0003'))
    const count=target=>target.evaluate(()=>window.sent)
    assert.equal((await count(tab))+(await count(page)),1)
    const owner=await count(page)?page:tab
    await owner.evaluate(()=>window.release())
    await owner.locator('#receipt').waitFor()
    await tab.close()
    await page.reload()
    await page.locator('#receipt').waitFor()
    await hidden()
    assert.equal(await page.evaluate(()=>localStorage.getItem('collect:sent:test0003')),'0x'+'a'.repeat(64))
    assert.deepEqual(errors,[])
    console.log('Browser checkout tests passed')
  } finally {
    await browser.close()
  }
}
run().catch(error=>{console.error(error);process.exitCode=1})
