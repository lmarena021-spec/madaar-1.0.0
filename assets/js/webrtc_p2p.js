/* مَدار Online Room — P2P WebRTC engine v3
   اصلاحات: echo cancellation, TURN servers, video quality, ICE restart */
(function(){
  'use strict';
  const W = window;

  /* ═══════════════════════════════════════════════
     TURN/STUN سرورهای رایگان — حیاتی برای NAT ایران
     بدون TURN دو نفر پشت ISP متفاوت نمی‌تونن وصل بشن
     ═══════════════════════════════════════════════ */
  const DEFAULT_ICE = [
    // STUN
    {urls:'stun:stun.l.google.com:19302'},
    {urls:'stun:stun1.l.google.com:19302'},
    {urls:'stun:stun.relay.metered.ca:80'},
    // TURN رایگان از OpenRelay (metered.ca)
    {urls:'turn:openrelay.metered.ca:80', username:'openrelayproject', credential:'openrelayproject'},
    {urls:'turn:openrelay.metered.ca:443', username:'openrelayproject', credential:'openrelayproject'},
    {urls:'turn:openrelay.metered.ca:443?transport=tcp', username:'openrelayproject', credential:'openrelayproject'},
    // TURN رایگان دوم
    {urls:'turn:relay1.expressturn.com:443', username:'efFSIGY8X0CKVXB4QO', credential:'d1xEfXBKmGXHLjpP'},
    // TURN رایگان سوم — Twilio-compatible
    {urls:'turn:global.relay.metered.ca:80', username:'dc2e390e01011ebb80abad08', credential:'vJbpLFoY8+VKjpGo'},
    {urls:'turn:global.relay.metered.ca:443?transport=tcp', username:'dc2e390e01011ebb80abad08', credential:'vJbpLFoY8+VKjpGo'},
  ];

  class MadarP2P {
    constructor(room, hooks={}){
      this.room=room; this.hooks=hooks; this.api=(room.apiBase||'')+'/online_p2p.php';
      this.myPeerId=''; this.localStream=null; this.screenStream=null;
      this.screenSenders=new Map(); this.peers=new Map(); this.tiles=new Map();
      this.camSenders=new Map();
      this.pollTimer=null; this.started=false; this.initialPollDone=false;
      this.micOn=false;
      this.camOn=false;
      this.screenOn=false;
      this._camAcquiring=false;
      this._micAcquiring=false;
      // استفاده از ICE servers سفارشی اگه از سرور داده شده باشه، وگرنه پیش‌فرض
      this.ice = (room.iceServers && room.iceServers.length) ? room.iceServers : DEFAULT_ICE;
    }

    async start(parent){
      this.parent=parent;
      parent.innerHTML='<div class="p2p-stage"><div class="p2p-badge">کلاس آنلاین مَدار · اتصال پایدار</div><div class="p2p-grid" id="p2p-grid"></div></div>';
      this.grid=parent.querySelector('#p2p-grid');
      this.localStream = new MediaStream();
      await this.register();
      this.addTile('local', this.room.userName+' (شما)', this.localStream, true, !!this.room.isHost, {user_id:this.room.userId,mic_on:0,cam_on:0,screen_on:0,is_host:this.room.isHost?1:0});
      this.started=true;
      this.poll();
      this.pollTimer=setInterval(()=>this.poll(),1200);
      document.addEventListener('fullscreenchange',()=>{
        if(!document.fullscreenElement && this.grid){
          this.grid.classList.remove('has-focused');
          this.tiles.forEach(t=>t.classList.remove('focused'));
        }
      });
      this.hooks.onReady&&this.hooks.onReady();
      return this;
    }

    async register(){
      const r=await this.post('register',{room_id:this.room.sessionId,name:this.room.displayName||this.room.userName,is_host:this.room.isHost?1:0,mic_on:this.micOn?1:0,cam_on:this.camOn?1:0,screen_on:0});
      if(!r.ok) throw new Error(r.error||'P2P register failed');
      this.myPeerId=r.my_id;
    }

    async updateState(){
      if(!this.myPeerId) return;
      this.addTile('local', this.room.userName+' (شما)', this.localStream, true, !!this.room.isHost, {user_id:this.room.userId,mic_on:this.micOn?1:0,cam_on:this.camOn?1:0,screen_on:0,is_host:this.room.isHost?1:0});
      this.post('state',{room_id:this.room.sessionId,my_id:this.myPeerId,mic_on:this.micOn?1:0,cam_on:this.camOn?1:0,screen_on:this.screenOn?1:0}).catch(()=>{});
    }

    /* ═══════════════════════════════════════════════
       POLLING & SIGNALING
       ═══════════════════════════════════════════════ */
    async poll(){
      if(!this.myPeerId) return;
      let r;
      try{ r=await this.post('poll',{room_id:this.room.sessionId,my_id:this.myPeerId}); }catch(e){return;}
      if(!r.ok){
        if(r.error==='peer_not_found'){
          try{
            for(const id of Array.from(this.peers.keys())) this.removePeer(id);
            await this.register(); await this.updateState();
            this.hooks.toast&&this.hooks.toast('اتصال کلاس دوباره برقرار شد.');
          }catch(e){}
        }
        if(r.error==='session_not_live'){
          this.hooks.toast&&this.hooks.toast('کلاس پایان یافته یا هنوز شروع نشده است.');
        }
        return;
      }
      const live=new Set((r.peers||[]).map(p=>p.peer_id));
      for(const p of (r.peers||[])) {
        this.hooks.onMeta&&this.hooks.onMeta(p);
        if(!this.peers.has(p.peer_id)) {
          await this.createPeer(p, this.myPeerId < p.peer_id);
          if(this.initialPollDone) this.hooks.toast&&this.hooks.toast((p.name||'یک نفر')+' وارد کلاس شد.');
        } else {
          this.updatePeerMeta(p);
        }
      }
      for(const id of Array.from(this.peers.keys())) {
        if(!live.has(id)){
          const nm=this.peers.get(id)?.peer?.name||'یک نفر';
          this.removePeer(id);
          this.hooks.toast&&this.hooks.toast(nm+' از کلاس خارج شد.');
        }
      }
      for(const m of (r.messages||[])) await this.handleSignal(m.from_peer_id, m.signal);
      for(const c of (r.commands||[])) await this.handleCommand(c.command);
      this.initialPollDone=true; this.layout();
    }

    updatePeerMeta(peer){
      this.hooks.onMeta&&this.hooks.onMeta(peer);
      const st=this.peers.get(peer.peer_id);
      if(st) st.peer=Object.assign(st.peer||{},peer);
      const tile=this.tiles.get(peer.peer_id);
      if(tile) this.applyTileState(tile, peer);
      const stl=this.tiles.get(peer.peer_id+'_screen');
      if(stl){
        if(+peer.screen_on) this.applyTileState(stl, Object.assign({},peer,{screen_on:1,cam_on:0,mic_on:0,is_host:0}));
        else this.removeTile(peer.peer_id+'_screen');
      }
    }

    /* ═══════════════════════════════════════════════
       PEER CONNECTION — با TURN و ICE restart
       ═══════════════════════════════════════════════ */
    async createPeer(peer, politeOffer){
      const pc=new RTCPeerConnection({
        iceServers: this.ice,
        iceCandidatePoolSize: 4,
        // اجبار به استفاده از relay (TURN) اگه مستقیم وصل نشد — iceTransportPolicy رو auto می‌ذاریم
        // اگه می‌خوای فقط TURN باشه: iceTransportPolicy:'relay'
      });
      const state={pc, peer, makingOffer:false, remoteStream:null, iceRestartCount:0};
      this.peers.set(peer.peer_id,state);

      // ترک‌های فعلی رو اضافه کن
      this.localStream.getTracks().forEach(t=>{
        try { pc.addTrack(t,this.localStream); } catch(e){}
      });
      if(this.screenStream){
        const tr=this.screenStream.getVideoTracks()[0];
        if(tr){ try{ this.screenSenders.set(peer.peer_id, pc.addTrack(tr,this.screenStream)); }catch(e){} }
      }

      pc.ontrack=ev=>{
        const st=this.peers.get(peer.peer_id); if(!st)return;
        const tr=ev.track;
        const hasVideo=!!(st.remoteStream&&st.remoteStream.getVideoTracks().length>0);
        const wantsScreen=tr.kind==='video' && (hasVideo || (!!(+((st.peer||peer).screen_on)) && !+((st.peer||peer).cam_on)));
        if(wantsScreen){
          if(!st.remoteScreenStream) st.remoteScreenStream=new MediaStream();
          if(!st.remoteScreenStream.getTracks().some(x=>x.id===tr.id)) st.remoteScreenStream.addTrack(tr);
          this.addTile(peer.peer_id+'_screen', (st.peer?.name||peer.name||'کاربر')+' · صفحه', st.remoteScreenStream, false, false, Object.assign({}, st.peer||peer, {screen_on:1, cam_on:0, mic_on:0, is_host:0}));
          return;
        }
        if(!st.remoteStream) st.remoteStream=new MediaStream();
        if(!st.remoteStream.getTracks().some(x=>x.id===tr.id)) st.remoteStream.addTrack(tr);
        this.addTile(peer.peer_id, (st.peer?.name||peer.name||'کاربر'), st.remoteStream, false, !!(st.peer?.is_host||peer.is_host), st.peer||peer);
      };
      pc.onicecandidate=ev=>{ if(ev.candidate) this.signal(peer.peer_id,{candidate:ev.candidate}); };

      // ICE restart خودکار وقتی اتصال fail شد
      pc.oniceconnectionstatechange=()=>{
        const iceState = pc.iceConnectionState;
        console.log(`ICE state [${peer.name}]:`, iceState);
        if(iceState === 'failed'){
          if(state.iceRestartCount < 3){
            state.iceRestartCount++;
            console.log(`ICE restart attempt ${state.iceRestartCount} for ${peer.name}`);
            pc.restartIce();
          } else {
            this.hooks.toast&&this.hooks.toast(`اتصال با ${peer.name||'کاربر'} قطع شد. لطفاً صفحه رو رفرش کنید.`,'er');
          }
        }
        if(iceState === 'connected' || iceState === 'completed'){
          state.iceRestartCount = 0; // ریست شمارنده
          // بهینه‌سازی bitrate ویدئو بعد از اتصال
          this._optimizeBitrate(pc);
        }
      };
      pc.onconnectionstatechange=()=>{
        if(['failed','closed'].includes(pc.connectionState)){
          setTimeout(()=>{ if(pc.connectionState!=='connected') this.removePeer(peer.peer_id); },10000);
        }
      };
      pc.onnegotiationneeded=async()=>{
        try{ state.makingOffer=true; await pc.setLocalDescription(await pc.createOffer()); await this.signal(peer.peer_id,{description:pc.localDescription}); }
        finally{ state.makingOffer=false; }
      };
      if(politeOffer){
        try{ await pc.setLocalDescription(await pc.createOffer()); await this.signal(peer.peer_id,{description:pc.localDescription}); }
        catch(e){console.warn(e);}
      }
    }

    /**
     * بهینه‌سازی bitrate ویدئو بعد از اتصال موفق
     */
    async _optimizeBitrate(pc){
      try {
        const senders = pc.getSenders();
        for(const sender of senders){
          if(sender.track && sender.track.kind === 'video'){
            const params = sender.getParameters();
            if(!params.encodings || !params.encodings.length){
              params.encodings = [{}];
            }
            // حداکثر bitrate 800kbps برای موبایل — تعادل کیفیت و سرعت
            params.encodings[0].maxBitrate = 800000;
            // حداقل bitrate 150kbps برای جلوگیری از freeze
            params.encodings[0].scaleResolutionDownBy = params.encodings[0].scaleResolutionDownBy || 1;
            await sender.setParameters(params);
          }
        }
      } catch(e){
        // بعضی مرورگرها پشتیبانی نمی‌کنن — مشکلی نیست
        console.warn('bitrate optimization skipped:', e.message);
      }
    }

    async handleSignal(from, signal){
      let st=this.peers.get(from);
      if(!st){ await this.createPeer({peer_id:from,name:'کاربر'}, false); st=this.peers.get(from); }
      const pc=st.pc;
      try{
        if(signal.description){
          const offerCollision=signal.description.type==='offer' && (st.makingOffer || pc.signalingState!=='stable');
          if(offerCollision && this.myPeerId > from) return;
          await pc.setRemoteDescription(signal.description);
          if(signal.description.type==='offer'){
            await pc.setLocalDescription(await pc.createAnswer());
            await this.signal(from,{description:pc.localDescription});
          }
        }
        else if(signal.candidate){ await pc.addIceCandidate(signal.candidate).catch(()=>{}); }
      }catch(e){ console.warn('handleSignal',e); }
    }

    async handleCommand(cmd){
      if(cmd==='mic_off') { await this.setMic(false); this.hooks.toast&&this.hooks.toast('میکروفون شما توسط مشاور بسته شد.'); }
      if(cmd==='cam_off') { await this.setCam(false); this.hooks.toast&&this.hooks.toast('دوربین شما توسط مشاور بسته شد.'); }
      if(cmd==='screen_off') { await this.stopScreen(); this.hooks.toast&&this.hooks.toast('اشتراک صفحه شما توسط مشاور بسته شد.'); }
      if(cmd==='kick') { this.hooks.toast&&this.hooks.toast('مشاور شما را از کلاس خارج کرد.'); setTimeout(()=>location.href=(this.room.exitUrl||'student/online_sessions.php'),800); }
    }

    async signal(to, signal){
      return this.post('signal',{room_id:this.room.sessionId,my_id:this.myPeerId,to_peer_id:to,signal});
    }

    async post(action, body){
      const csrf=window.MADAR?.csrf||document.querySelector('meta[name="csrf-token"]')?.content||'';
      const res=await fetch(`${this.api}?action=${encodeURIComponent(action)}&room_id=${this.room.sessionId}`,{
        method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        credentials:'include',
        body:JSON.stringify(Object.assign({_csrf:csrf},body||{}))
      });
      return res.json();
    }

    /* ═══════════════════════════════════════════════
       TILE MANAGEMENT
       ═══════════════════════════════════════════════ */
    addTile(id,name,stream,isLocal,isHost=false,meta={}){
      if(this.hooks.onTile && this.hooks.onTile({id,name,stream,isLocal,isHost,meta})===true) return;
      let tile=this.tiles.get(id);
      if(!tile){
        tile=document.createElement('div');
        tile.className='p2p-tile';
        tile.dataset.peer=id;
        tile.innerHTML=`<video ${isLocal?'muted':''} playsinline autoplay></video><div class="p2p-avatar"></div><div class="p2p-status"><span class="mic" title="میکروفون"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3M8 21h8"/></svg></span><span class="cam" title="دوربین"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 7a3 3 0 0 1 3-3h7a3 3 0 0 1 3 3v10a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3V7z"/><path d="M17 10l5-3v10l-5-3z"/></svg></span><span class="screen" title="اشتراک صفحه"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4"/></svg></span></div><div class="p2p-tile-actions"><button class="p2p-tile-btn" type="button" title="بزرگ‌نمایی"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H3v5M16 3h5v5M8 21H3v-5M21 16v5h-5"/></svg></button></div><div class="p2p-name"></div>`;
        tile.querySelector('.p2p-tile-btn').addEventListener('click',()=>this.focusTile(id));
        this.grid.appendChild(tile);
        this.tiles.set(id,tile);
      }
      const v=tile.querySelector('video');
      if(v.srcObject!==stream) v.srcObject=stream;
      tile.querySelector('.p2p-name').textContent=name;
      tile.querySelector('.p2p-avatar').textContent=(name||'?').trim().slice(0,2);
      this.applyTileState(tile,Object.assign({is_host:isHost?1:0},meta));
      this.layout();
    }

    applyTileState(tile,meta){
      const mic=!!(+meta.mic_on), cam=!!(+meta.cam_on), screen=!!(+meta.screen_on), host=!!(+meta.is_host);
      tile.classList.toggle('is-host',host);
      tile.classList.toggle('is-screen',screen);
      tile.classList.toggle('has-video',cam||screen);
      tile.querySelector('.mic')?.classList.toggle('on',mic);
      tile.querySelector('.cam')?.classList.toggle('on',cam);
      tile.querySelector('.screen')?.classList.toggle('on',screen);
    }

    layout(){
      if(!this.grid) return;
      const tiles=[...this.tiles.values()]; const n=this.tiles.size;
      const focused=this.grid.classList.contains('has-focused');
      const hasScreen=tiles.some(t=>t.classList.contains('is-screen'));
      const hasHost=tiles.some(t=>t.classList.contains('is-host'));
      this.grid.className='p2p-grid count-'+Math.min(6,Math.max(1,n))+(focused?' has-focused':'')+(hasScreen?' has-screen':'')+(hasHost?' has-host':'');
      tiles.forEach(t=>t.classList.remove('is-main'));
      const main=hasScreen?tiles.find(t=>t.classList.contains('is-screen')):(tiles.find(t=>t.classList.contains('is-host'))||tiles[0]);
      main&&main.classList.add('is-main');
    }

    removeTile(id){ this.hooks.onRemoveTile&&this.hooks.onRemoveTile(id); const tile=this.tiles.get(id); if(tile){tile.remove(); this.tiles.delete(id);} this.layout(); }
    removePeer(id){ const st=this.peers.get(id); if(st){ try{st.pc.close()}catch(e){} this.peers.delete(id); } this.screenSenders.delete(id); this.camSenders.delete(id); this.removeTile(id); this.removeTile(id+'_screen'); }

    /* ═══════════════════════════════════════════════
       CAMERA — فقط دوربین واقعی
       ═══════════════════════════════════════════════ */
    async _acquireCamera(){
      if(this.localStream.getVideoTracks().length > 0) return this.localStream;
      if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){
        this.hooks.toast&&this.hooks.toast('دسترسی به دوربین فقط در بستر امن HTTPS یا localhost امکان‌پذیر است.','er');
        return null;
      }
      let camStream = null;
      // استراتژی ۱: دوربین جلو 640p (سبک‌تر، سریع‌تر)
      try {
        camStream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode:'user', width:{ideal:640}, height:{ideal:480}, frameRate:{ideal:24, max:30} },
          audio: false
        });
      } catch(e1) {
        console.warn('Cam strategy 1 failed:', e1.name);
      }
      // استراتژی ۲: video:true ساده
      if(!camStream){
        try { camStream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false }); }
        catch(e2) { console.warn('Cam strategy 2 failed:', e2.name); }
      }
      // استراتژی ۳: enumerate + deviceId
      if(!camStream){
        try {
          const devs = await navigator.mediaDevices.enumerateDevices();
          for(const d of devs.filter(d=>d.kind==='videoinput')){
            try {
              camStream = await navigator.mediaDevices.getUserMedia({ video:{deviceId:{exact:d.deviceId}}, audio:false });
              if(camStream?.getVideoTracks().length) break;
            } catch(e3){}
          }
        } catch(e4){}
      }
      // استراتژی ۴: بدون constraint
      if(!camStream){
        try { camStream = await navigator.mediaDevices.getUserMedia({ video:{} }); }
        catch(e5) { console.warn('Cam strategy 4 failed:', e5.name); }
      }
      if(!camStream || !camStream.getVideoTracks().length){
        let msg='دسترسی به دوربین مسدود شد.';
        try{ if(document.featurePolicy && !document.featurePolicy.allowsFeature('camera')) msg='سرور دسترسی دوربین را مسدود کرده. صفحه رو رفرش کنید.'; }catch(p){}
        this.hooks.toast&&this.hooks.toast(msg,'er');
        return null;
      }
      return camStream;
    }

    async _addCamTrackToPeers(track){
      this.localStream.addTrack(track);
      for(const [pid, {pc}] of this.peers.entries()){
        try { this.camSenders.set(pid, pc.addTrack(track, this.localStream)); }
        catch(e){ console.warn('addTrack to peer', pid, 'failed:', e); }
      }
      track.onended = () => {
        this.camOn = false; this.updateState();
        this.hooks.toast&&this.hooks.toast('دوربین قطع شد.','wn');
      };
    }

    _removeCamTrackFromPeers(){
      for(const t of this.localStream.getVideoTracks()){ t.stop(); this.localStream.removeTrack(t); }
      for(const [pid, sender] of this.camSenders.entries()){
        const st = this.peers.get(pid);
        if(st && sender){ try { st.pc.removeTrack(sender); } catch(e){} }
      }
      this.camSenders.clear();
    }

    async setCam(on){
      if(on){
        const existing = this.localStream.getVideoTracks();
        if(existing.length > 0){ existing.forEach(t=>t.enabled=true); this.camOn=true; await this.updateState(); return true; }
        if(this._camAcquiring) return false;
        this._camAcquiring = true;
        try {
          const camStream = await this._acquireCamera();
          if(!camStream){ return false; }
          const track = camStream.getVideoTracks()[0];
          if(!track){ this.hooks.toast&&this.hooks.toast('دوربین ویدئویی پیدا نشد.','er'); return false; }
          track.enabled = true;
          await this._addCamTrackToPeers(track);
          this.camOn = true;
          await this.updateState();
          return true;
        } catch(e){
          console.error('setCam error:', e);
          this.hooks.toast&&this.hooks.toast('خطا در فعال‌سازی دوربین: '+(e.message||''),'er');
          return false;
        } finally { this._camAcquiring = false; }
      } else {
        this._removeCamTrackFromPeers();
        this.camOn = false;
        await this.updateState();
        return false;
      }
    }

    async toggleCam(){
      if(!this.room.permissions.cam && !this.room.isHost) return false;
      return this.setCam(!this.camOn);
    }
    async forceCam(on){ return this.setCam(on); }

    /* ═══════════════════════════════════════════════
       MICROPHONE — با echo cancellation و noise suppression
       ═══════════════════════════════════════════════ */
    async setMic(on){
      if(on){
        const existing = this.localStream.getAudioTracks();
        if(existing.length > 0){ existing.forEach(t=>t.enabled=true); this.micOn=true; await this.updateState(); return true; }
        if(this._micAcquiring) return false;
        this._micAcquiring = true;
        try {
          if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){
            this.hooks.toast&&this.hooks.toast('دسترسی به میکروفون فقط در HTTPS امکان‌پذیر است.','er');
            return false;
          }
          // Echo cancellation + noise suppression + auto gain control
          const s = await navigator.mediaDevices.getUserMedia({
            audio: {
              echoCancellation: true,
              noiseSuppression: true,
              autoGainControl: true,
              // بهینه برای گفتگو
              channelCount: 1,
              sampleRate: { ideal: 48000 },
              sampleSize: { ideal: 16 }
            }
          });
          const t = s.getAudioTracks()[0];
          if(t){
            t.enabled = true;
            this.localStream.addTrack(t);
            for(const {pc} of this.peers.values()){
              try { pc.addTrack(t,this.localStream); } catch(e){}
            }
            t.onended = () => { this.micOn = false; this.updateState(); };
          }
          this.micOn = true;
          await this.updateState();
          return true;
        } catch(e){
          console.warn('mic err:', e);
          this.hooks.toast&&this.hooks.toast('دسترسی به میکروفون مسدود است. آیکون قفل 🔒 → Microphone → Allow','er');
          return false;
        } finally { this._micAcquiring = false; }
      } else {
        this.localStream.getAudioTracks().forEach(t=>{ t.enabled=false; });
        this.micOn = false;
        await this.updateState();
        return false;
      }
    }

    async toggleMic(){
      if(!this.room.permissions.mic && !this.room.isHost) return false;
      return this.setMic(!this.micOn);
    }
    async forceMic(on){ return this.setMic(on); }

    /* ═══════════════════════════════════════════════
       SCREEN SHARE
       ═══════════════════════════════════════════════ */
    async toggleScreen(){
      if(!this.room.permissions.screen && !this.room.isHost) return false;
      if(this.screenStream){ await this.stopScreen(); return false; }
      try{
        this.screenStream=await navigator.mediaDevices.getDisplayMedia({video:true,audio:false});
        const screenTrack=this.screenStream.getVideoTracks()[0];
        if(screenTrack) screenTrack.contentHint='detail';
        this.screenSenders.clear();
        for(const [pid,{pc}] of this.peers.entries()){
          try{ this.screenSenders.set(pid, pc.addTrack(screenTrack,this.screenStream)); }catch(e){}
        }
        this.screenOn=true;
        this.addTile('local_screen','اشتراک صفحه شما',this.screenStream,true,false,{user_id:this.room.userId,mic_on:0,cam_on:0,screen_on:1,is_host:0});
        await this.updateState();
        screenTrack.onended=()=>this.stopScreen();
        return true;
      }catch(e){
        this.hooks.toast&&this.hooks.toast('اشتراک صفحه لغو شد یا پشتیبانی نمی‌شود.');
        return false;
      }
    }

    async stopScreen(){
      for(const [pid,sender] of this.screenSenders.entries()){
        const st=this.peers.get(pid);
        if(st&&sender){ try{st.pc.removeTrack(sender)}catch(e){} }
      }
      this.screenSenders.clear();
      if(this.screenStream){this.screenStream.getTracks().forEach(t=>t.stop()); this.screenStream=null;}
      this.screenOn=false;
      this.removeTile('local_screen');
      await this.updateState();
    }

    focusTile(id){
      const tile=this.tiles.get(id); if(!tile)return;
      const focused=tile.classList.toggle('focused');
      this.grid.classList.toggle('has-focused',focused);
      if(focused && tile.requestFullscreen) tile.requestFullscreen().catch(()=>{});
      else if(document.fullscreenElement) document.exitFullscreen().catch(()=>{});
    }

    async leave(){
      clearInterval(this.pollTimer);
      if(this.myPeerId) await this.post('leave',{room_id:this.room.sessionId,my_id:this.myPeerId}).catch(()=>{});
      for(const id of Array.from(this.peers.keys())) this.removePeer(id);
      [this.localStream,this.screenStream].forEach(s=>s&&s.getTracks().forEach(t=>t.stop()));
    }
  }
  W.MadarP2P=MadarP2P;
})();
