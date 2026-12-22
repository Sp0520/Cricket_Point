/**
 * CricketField3D
 * High-graphics Three.js & GSAP 3D Cricket Stadium, Scoreboard Jumbotron,
 * Articulated Players & Broadcast Ball/Shot Simulator.
 */
class CricketField3D {
    constructor(containerId, options = {}) {
        this.container = document.getElementById(containerId);
        if (!this.container) {
            console.error(`Container #${containerId} not found`);
            return;
        }

        this.options = Object.assign({
            isInteractive: true,
            isMini: false,
            theme: 'dark',
            lighting: 'night', // 'night' | 'day'
            showLabels: true,
            onPlayerSelect: null
        }, options);

        this.scene = null;
        this.camera = null;
        this.renderer = null;
        this.controls = null;
        this.players = {};
        this.playerMeta = {};
        this.playerLabels = {};
        this.stumps = { striker: [], bowler: [] };
        this.bails = { striker: [], bowler: [] };
        this.ball = null;
        this.ballTrail = null;
        this.ballParticles = [];
        this.celebrationParticles = [];
        this.wagonLines = [];
        this.fieldSetup = 'normal';
        this.activeInnings = 1;
        this.lastBallId = null;
        this.currentOverNum = null;
        this.isAnimating = false;
        this.activeBallTimeline = null;
        this.activeOverlayEls = [];
        this.currentCameraView = 'broadcast';
        this.droneAngle = 0;
        this.clock = new THREE.Clock();
        this.labelsVisible = this.options.showLabels;
        this.lightingMode = this.options.lighting;
        this.selectedPlayerId = null;
        this.latestMatchData = null;

        // Lighting & atmosphere refs
        this.ambientLight = null;
        this.hemiLight = null;
        this.mainLight = null;
        this.rimLight = null;
        this.floodlightBeams = [];
        this.floodlightSpots = [];
        this.skyMesh = null;
        this.starField = null;

        // Dynamic canvas textures
        this.jumbotronCanvas = null;
        this.jumbotronCtx = null;
        this.jumbotronTexture = null;
        this.ledCanvas = null;
        this.ledCtx = null;
        this.ledTexture = null;
        this.ledScrollX = 0;
        this.ledFlashColor = null;
        this.ledFlashUntil = 0;

        // Parent group for rotating entire field on over completion
        this.fieldGroup = null;

        // Upgraded 3D Broadcast & Hawk-Eye overlay state
        this.slowMoEnabled = false;
        this.ballLight = null;
        this.ballCorona = null;
        this.stumpLedStrips = [];
        this.wagon3dGroup = null;
        this.wagon3dVisible = false;
        this.pitchMap3dGroup = null;
        this.pitchMap3dVisible = false;
        this.recentAnalyticsBalls = [];
        this._followLook = new THREE.Vector3(0, 1.5, 4);
        this._followTargetPos = new THREE.Vector3(24, 16, -34);
        this._followTargetLook = new THREE.Vector3(0, 1.4, 6);
        this._labelVec = new THREE.Vector3();
        this._viewW = 640;
        this._viewH = 420;
        this._boundAnimate = this.animate.bind(this);
        this._isLowPower = (typeof window !== 'undefined') && (
            window.innerWidth <= 768 ||
            (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 4)
        );

        // Colors
        this.colors = {
            grassLight: 0x1d5e28,
            grassDark: 0x14461d,
            pitch: 0xc9ab7c,
            crease: 0xf8fafc,
            wicket: 0xe6b87d,
            ball: 0xffffff,
            boundary: 0x0d6efd,
            floodlight: 0xffffff,
            battingTeam: 0xffb703, // Broadcast Gold
            bowlingTeam: 0x00d4ff, // Electric Cyan
            keeperTeam: 0x15d17a   // Emerald
        };

        // Fielder positions for each preset (X, Z)
        this.fieldPresets = {
            normal: {
                keeper: { x: 0, z: 14.5, name: 'Wicket Keeper', short: 'WK', role: 'keeper' },
                bowler: { x: 0, z: -11.5, name: 'Bowler', short: 'BOWL', role: 'bowler' },
                slip: { x: 2.2, z: 13.0, name: 'First Slip', short: 'SLIP', role: 'fielder' },
                point: { x: -23, z: 4, name: 'Point', short: 'PNT', role: 'fielder' },
                cover: { x: -22, z: -12, name: 'Cover', short: 'COV', role: 'fielder' },
                midOff: { x: -11, z: -22, name: 'Mid Off', short: 'MOFF', role: 'fielder' },
                midOn: { x: 11, z: -22, name: 'Mid On', short: 'MON', role: 'fielder' },
                midWicket: { x: 22, z: -10, name: 'Mid Wicket', short: 'MWKT', role: 'fielder' },
                squareLeg: { x: 23, z: 4, name: 'Square Leg', short: 'SQL', role: 'fielder' },
                fineLeg: { x: 16, z: 27, name: 'Fine Leg', short: 'FLEG', role: 'fielder' },
                thirdMan: { x: -16, z: 27, name: 'Third Man', short: '3MAN', role: 'fielder' }
            },
            powerplay: {
                keeper: { x: 0, z: 14.5, name: 'Wicket Keeper', short: 'WK', role: 'keeper' },
                bowler: { x: 0, z: -11.5, name: 'Bowler', short: 'BOWL', role: 'bowler' },
                slip: { x: 2.2, z: 13.0, name: 'First Slip', short: 'SLIP', role: 'fielder' },
                point: { x: -19, z: 3, name: 'Point', short: 'PNT', role: 'fielder' },
                cover: { x: -17, z: -7, name: 'Cover', short: 'COV', role: 'fielder' },
                midOff: { x: -10, z: -19, name: 'Mid Off', short: 'MOFF', role: 'fielder' },
                midOn: { x: 10, z: -19, name: 'Mid On', short: 'MON', role: 'fielder' },
                midWicket: { x: 17, z: -7, name: 'Mid Wicket', short: 'MWKT', role: 'fielder' },
                squareLeg: { x: 19, z: 3, name: 'Square Leg', short: 'SQL', role: 'fielder' },
                fineLeg: { x: 35, z: 40, name: 'Deep Fine Leg', short: 'DFLEG', role: 'fielder' },
                thirdMan: { x: -38, z: 36, name: 'Deep Third Man', short: 'D3M', role: 'fielder' }
            },
            defensive: {
                keeper: { x: 0, z: 14.5, name: 'Wicket Keeper', short: 'WK', role: 'keeper' },
                bowler: { x: 0, z: -11.5, name: 'Bowler', short: 'BOWL', role: 'bowler' },
                slip: { x: 3.0, z: 13.5, name: 'First Slip', short: 'SLIP', role: 'fielder' },
                point: { x: -24, z: 3, name: 'Point', short: 'PNT', role: 'fielder' },
                deepCover: { x: -44, z: -24, name: 'Deep Cover', short: 'DCOV', role: 'fielder' },
                longOff: { x: -24, z: -47, name: 'Long Off', short: 'LOFF', role: 'fielder' },
                longOn: { x: 24, z: -47, name: 'Long On', short: 'LON', role: 'fielder' },
                deepMidWicket: { x: 44, z: -24, name: 'Deep Mid Wicket', short: 'DMW', role: 'fielder' },
                deepSquareLeg: { x: 47, z: 6, name: 'Deep Square Leg', short: 'DSQL', role: 'fielder' },
                fineLeg: { x: 18, z: 24, name: 'Fine Leg', short: 'FLEG', role: 'fielder' },
                thirdMan: { x: -20, z: 24, name: 'Third Man', short: '3MAN', role: 'fielder' }
            },
            attacking: {
                keeper: { x: 0, z: 13.8, name: 'Wicket Keeper', short: 'WK', role: 'keeper' },
                bowler: { x: 0, z: -11.5, name: 'Bowler', short: 'BOWL', role: 'bowler' },
                slip1: { x: 1.9, z: 13.0, name: 'First Slip', short: '1SLIP', role: 'fielder' },
                slip2: { x: 3.6, z: 12.4, name: 'Second Slip', short: '2SLIP', role: 'fielder' },
                gully: { x: -5.5, z: 10.5, name: 'Gully', short: 'GUL', role: 'fielder' },
                sillyMidOff: { x: -5.5, z: -4, name: 'Silly Mid Off', short: 'SMOF', role: 'fielder' },
                sillyMidOn: { x: 5.5, z: -4, name: 'Silly Mid On', short: 'SMON', role: 'fielder' },
                shortLeg: { x: 4.5, z: 8.5, name: 'Short Leg', short: 'SHLG', role: 'fielder' },
                point: { x: -20, z: 2, name: 'Point', short: 'PNT', role: 'fielder' },
                midOff: { x: -10, z: -21, name: 'Mid Off', short: 'MOFF', role: 'fielder' },
                midOn: { x: 10, z: -21, name: 'Mid On', short: 'MON', role: 'fielder' }
            },
            custom: {
                keeper: { x: 0, z: 14.5, name: 'Wicket Keeper', short: 'WK', role: 'keeper' },
                bowler: { x: 0, z: -11.5, name: 'Bowler', short: 'BOWL', role: 'bowler' },
                slip: { x: 2.2, z: 13.0, name: 'First Slip', short: 'SLIP', role: 'fielder' },
                point: { x: -22, z: 2, name: 'Point', short: 'PNT', role: 'fielder' },
                cover: { x: -32, z: -16, name: 'Deep Cover', short: 'DCOV', role: 'fielder' },
                midOff: { x: -16, z: -36, name: 'Long Off', short: 'LOFF', role: 'fielder' },
                midOn: { x: 16, z: -36, name: 'Long On', short: 'LON', role: 'fielder' },
                midWicket: { x: 32, z: -16, name: 'Deep Mid Wicket', short: 'DMW', role: 'fielder' },
                squareLeg: { x: 22, z: 2, name: 'Square Leg', short: 'SQL', role: 'fielder' },
                fineLeg: { x: 30, z: 36, name: 'Deep Fine Leg', short: 'DFLEG', role: 'fielder' },
                thirdMan: { x: -30, z: 36, name: 'Deep Third Man', short: 'D3M', role: 'fielder' }
            }
        };

        this.init();
    }

    init() {
        // HTML Overlay container for interactive in-ground player cards
        this.labelOverlay = document.createElement('div');
        this.labelOverlay.className = 'field3d-label-overlay';
        this.labelOverlay.style.position = 'absolute';
        this.labelOverlay.style.top = '0';
        this.labelOverlay.style.left = '0';
        this.labelOverlay.style.width = '100%';
        this.labelOverlay.style.height = '100%';
        this.labelOverlay.style.pointerEvents = 'none';
        this.labelOverlay.style.overflow = 'hidden';
        this.labelOverlay.style.zIndex = '4';
        this.container.style.position = 'relative';
        this.container.appendChild(this.labelOverlay);

        // Three.js Scene
        this.scene = new THREE.Scene();
        this.scene.background = new THREE.Color(0x060b10);
        this.scene.fog = new THREE.FogExp2(0x060b10, 0.0042);

        const width = this.container.clientWidth || 640;
        const height = this.container.clientHeight || 420;
        this._viewW = width;
        this._viewH = height;

        // Camera
        this.camera = new THREE.PerspectiveCamera(44, width / height, 0.2, 600);
        this.updateResponsiveFov(width, height);

        // Fast, High-Clarity WebGL Renderer (smart DPR cap for smooth 60 FPS)
        this.renderer = new THREE.WebGLRenderer({
            antialias: !this._isLowPower,
            alpha: false,
            powerPreference: 'high-performance'
        });
        this.renderer.setSize(width, height);
        const maxDpr = (this._isLowPower || this.options.isMini) ? 1.25 : 1.5;
        this.renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, maxDpr));
        this.renderer.shadowMap.enabled = true;
        this.renderer.shadowMap.type = THREE.PCFShadowMap;
        this.renderer.toneMapping = THREE.ACESFilmicToneMapping;
        this.renderer.toneMappingExposure = 1.24;
        if (THREE.sRGBEncoding !== undefined) {
            this.renderer.outputEncoding = THREE.sRGBEncoding;
        }
        this.renderer.domElement.style.display = 'block';
        this.renderer.domElement.style.width = '100%';
        this.renderer.domElement.style.height = '100%';
        this.container.appendChild(this.renderer.domElement);

        // Controls
        if (this.options.isInteractive && THREE.OrbitControls) {
            this.controls = new THREE.OrbitControls(this.camera, this.renderer.domElement);
            this.controls.enableDamping = true;
            this.controls.dampingFactor = 0.06;
            this.controls.maxPolarAngle = Math.PI / 2 - 0.04;
            this.controls.minDistance = 9;
            this.controls.maxDistance = 175;
            this.controls.target.set(0, 1, 0);
        }

        // Parent Field Group
        this.fieldGroup = new THREE.Group();
        this.scene.add(this.fieldGroup);

        // Build World
        this.buildSkyAndLighting();
        this.buildGround();
        this.buildPitch();
        this.buildWickets();
        this.buildBoundaryAndStadium();
        this.buildJumbotronScoreboard();
        this.buildBall();
        this.buildUmpires();
        this.setupInitialPlayers();

        // Set initial camera immediately (no initial slow tween)
        this.setCameraView('broadcast', true);

        // Resize observer & window resize
        this.updateLabelDensity(width);
        this._resizeHandler = this.onResize.bind(this);
        window.addEventListener('resize', this._resizeHandler);
        if (typeof ResizeObserver !== 'undefined') {
            this._resizeObserver = new ResizeObserver(() => this.onResize());
            this._resizeObserver.observe(this.container);
        }

        // Start render loop
        this.animate();
    }

    buildSkyAndLighting() {
        // Soft glowing floodlight atmosphere & horizon gradient sky
        const skyGeom = new THREE.SphereGeometry(290, 40, 28);
        const skyMat = new THREE.ShaderMaterial({
            side: THREE.BackSide,
            depthWrite: false,
            uniforms: {
                topColor: { value: new THREE.Color(0x040916) },
                midColor: { value: new THREE.Color(0x0d1b2f) },
                horizonColor: { value: new THREE.Color(0x1b3048) },
                glowColor: { value: new THREE.Color(0x2d6aa3) }
            },
            vertexShader: `
                varying vec3 vWorldPosition;
                void main() {
                    vec4 worldPosition = modelMatrix * vec4(position, 1.0);
                    vWorldPosition = worldPosition.xyz;
                    gl_Position = projectionMatrix * viewMatrix * worldPosition;
                }
            `,
            fragmentShader: `
                uniform vec3 topColor;
                uniform vec3 midColor;
                uniform vec3 horizonColor;
                uniform vec3 glowColor;
                varying vec3 vWorldPosition;
                void main() {
                    float h = clamp(normalize(vWorldPosition).y, -0.1, 1.0);
                    vec3 lowMix = mix(horizonColor, midColor, smoothstep(0.0, 0.25, h));
                    vec3 col = mix(lowMix, topColor, smoothstep(0.18, 0.85, h));
                    // Realistic stadium city-glow band along horizon
                    float horizonGlow = exp(-abs(h - 0.02) * 8.5) * 0.34;
                    col += glowColor * horizonGlow;
                    gl_FragColor = vec4(col, 1.0);
                }
            `
        });
        this.skyMesh = new THREE.Mesh(skyGeom, skyMat);
        this.scene.add(this.skyMesh);

        // Realistic distant stadium dust/haze motes catching the floodlights
        if (!this.options.isMini) {
            const hazeCount = this._isLowPower ? 55 : 90;
            const hazePos = new Float32Array(hazeCount * 3);
            for (let i = 0; i < hazeCount; i++) {
                const a = Math.random() * Math.PI * 2;
                const rad = 18 + Math.random() * 52;
                hazePos[i * 3] = Math.cos(a) * rad;
                hazePos[i * 3 + 1] = 2 + Math.random() * 32;
                hazePos[i * 3 + 2] = Math.sin(a) * rad;
            }
            const hazeGeom = new THREE.BufferGeometry();
            hazeGeom.setAttribute('position', new THREE.BufferAttribute(hazePos, 3));
            const hazeMat = new THREE.PointsMaterial({
                color: 0xe2f2ff,
                size: 0.45,
                transparent: true,
                opacity: 0.16,
                depthWrite: false
            });
            this.stadiumHaze = new THREE.Points(hazeGeom, hazeMat);
            this.scene.add(this.stadiumHaze);
        }

        // Subtle starfield for night stadium sky
        const starCount = this._isLowPower ? 180 : 260;
        const starPositions = new Float32Array(starCount * 3);
        for (let i = 0; i < starCount; i++) {
            const theta = Math.random() * Math.PI * 2;
            const phi = Math.random() * Math.PI * 0.42;
            const r = 245;
            starPositions[i * 3] = r * Math.sin(phi) * Math.cos(theta);
            starPositions[i * 3 + 1] = r * Math.cos(phi) + 15;
            starPositions[i * 3 + 2] = r * Math.sin(phi) * Math.sin(theta);
        }
        const starGeom = new THREE.BufferGeometry();
        starGeom.setAttribute('position', new THREE.BufferAttribute(starPositions, 3));
        const starMat = new THREE.PointsMaterial({
            color: 0xdbeafe,
            size: 1.1,
            transparent: true,
            opacity: 0.75
        });
        this.starField = new THREE.Points(starGeom, starMat);
        this.scene.add(this.starField);

        // Glowing Moon disc for night mode
        const moonCanvas = document.createElement('canvas');
        moonCanvas.width = 128;
        moonCanvas.height = 128;
        const mCtx = moonCanvas.getContext('2d');
        const mg = mCtx.createRadialGradient(64, 64, 14, 64, 64, 62);
        mg.addColorStop(0, 'rgba(255, 252, 235, 1)');
        mg.addColorStop(0.32, 'rgba(241, 245, 249, 0.88)');
        mg.addColorStop(0.55, 'rgba(186, 230, 253, 0.25)');
        mg.addColorStop(1, 'rgba(186, 230, 253, 0)');
        mCtx.fillStyle = mg;
        mCtx.fillRect(0, 0, 128, 128);
        this.moonSprite = new THREE.Sprite(new THREE.SpriteMaterial({
            map: new THREE.CanvasTexture(moonCanvas),
            transparent: true,
            depthWrite: false,
            opacity: 0.9
        }));
        this.moonSprite.position.set(-105, 92, 130);
        this.moonSprite.scale.set(28, 28, 1);
        this.moonSprite.visible = (this.lightingMode === 'night');
        this.scene.add(this.moonSprite);

        // Soft drifting cloud wisps visible in Day & Sunset modes
        this.cloudGroup = new THREE.Group();
        const cloudCanvas = document.createElement('canvas');
        cloudCanvas.width = 256;
        cloudCanvas.height = 128;
        const cCtx = cloudCanvas.getContext('2d');
        const cg = cCtx.createRadialGradient(128, 64, 10, 128, 64, 120);
        cg.addColorStop(0, 'rgba(255,255,255,0.6)');
        cg.addColorStop(1, 'rgba(255,255,255,0)');
        cCtx.fillStyle = cg;
        cCtx.fillRect(0, 0, 256, 128);
        const cloudTex = new THREE.CanvasTexture(cloudCanvas);
        for (let ci = 0; ci < 8; ci++) {
            const sp = new THREE.Sprite(new THREE.SpriteMaterial({
                map: cloudTex,
                transparent: true,
                depthWrite: false,
                opacity: 0.42
            }));
            const a = (ci / 8) * Math.PI * 2;
            sp.position.set(Math.cos(a) * 165, 68 + (ci % 3) * 14, Math.sin(a) * 165);
            sp.scale.set(95, 38, 1);
            this.cloudGroup.add(sp);
        }
        this.cloudGroup.visible = (this.lightingMode !== 'night');
        this.scene.add(this.cloudGroup);

        // Warm/cool stadium broadcast lighting rig
        this.ambientLight = new THREE.AmbientLight(0xdcebff, 0.52);
        this.scene.add(this.ambientLight);

        this.hemiLight = new THREE.HemisphereLight(0xcbe6ff, 0x1c4522, 0.68);
        this.scene.add(this.hemiLight);

        this.mainLight = new THREE.DirectionalLight(0xfff6e5, 1.32);
        this.mainLight.position.set(46, 82, -36);
        this.mainLight.castShadow = true;
        const shadowSize = (this.options.isMini || this._isLowPower) ? 512 : 1024;
        this.mainLight.shadow.mapSize.width = shadowSize;
        this.mainLight.shadow.mapSize.height = shadowSize;
        this.mainLight.shadow.camera.near = 5;
        this.mainLight.shadow.camera.far = 240;
        const d = 76;
        this.mainLight.shadow.camera.left = -d;
        this.mainLight.shadow.camera.right = d;
        this.mainLight.shadow.camera.top = d;
        this.mainLight.shadow.camera.bottom = -d;
        this.mainLight.shadow.bias = -0.00035;
        this.scene.add(this.mainLight);

        // Cool stadium rim light from opposite side for player & stump separation
        this.rimLight = new THREE.DirectionalLight(0x93c5fd, 0.55);
        this.rimLight.position.set(-52, 56, 52);
        this.scene.add(this.rimLight);

        // Subtle warm cross-fill light (emulates 4-tower floodlight shadow softening)
        this.fillLight = new THREE.DirectionalLight(0xfef3c7, 0.34);
        this.fillLight.position.set(-40, 48, -44);
        this.scene.add(this.fillLight);
    }

    setLightingMode(mode) {
        if (mode === 'day' || mode === 'sunset' || mode === 'night') {
            this.lightingMode = mode;
        } else {
            this.lightingMode = 'night';
        }
        const isDay = this.lightingMode === 'day';
        const isSunset = this.lightingMode === 'sunset';

        if (this.skyMesh) {
            const u = this.skyMesh.material.uniforms;
            u.topColor.value.setHex(isDay ? 0x1a68a6 : (isSunset ? 0x261d4a : 0x040916));
            u.midColor.value.setHex(isDay ? 0x56a7e0 : (isSunset ? 0x7a3b52 : 0x0d1b2f));
            u.horizonColor.value.setHex(isDay ? 0xc2e6ff : (isSunset ? 0xf59e0b : 0x1b3048));
            u.glowColor.value.setHex(isDay ? 0xffe8b5 : (isSunset ? 0xfb7185 : 0x2d6aa3));
        }
        if (this.stadiumHaze) this.stadiumHaze.visible = !isDay;
        if (this.starField) this.starField.visible = this.lightingMode === 'night';
        if (this.moonSprite) this.moonSprite.visible = this.lightingMode === 'night';
        if (this.cloudGroup) {
            this.cloudGroup.visible = this.lightingMode !== 'night';
            this.cloudGroup.children.forEach(c => {
                c.material.color.setHex(isSunset ? 0xfdba74 : 0xffffff);
            });
        }
        this.scene.fog.color.setHex(isDay ? 0xb4ddf7 : (isSunset ? 0x6b3b4e : 0x0a131f));
        this.scene.fog.density = isDay ? 0.0018 : (isSunset ? 0.0026 : 0.0033);
        this.scene.background.setHex(isDay ? 0x76c0ed : (isSunset ? 0x45243b : 0x060b14));

        if (this.ambientLight) this.ambientLight.intensity = isDay ? 0.78 : (isSunset ? 0.58 : 0.52);
        if (this.hemiLight) {
            this.hemiLight.intensity = isDay ? 0.92 : (isSunset ? 0.74 : 0.68);
            this.hemiLight.color.setHex(isSunset ? 0xfde68a : 0xcbe6ff);
        }
        if (this.mainLight) {
            this.mainLight.intensity = isDay ? 1.55 : (isSunset ? 1.65 : 1.32);
            this.mainLight.color.setHex(isDay ? 0xfffaf0 : (isSunset ? 0xffb36b : 0xfff6e5));
            if (isSunset) this.mainLight.position.set(78, 28, -42);
            else this.mainLight.position.set(46, 82, -36);
        }
        if (this.rimLight) this.rimLight.intensity = isDay ? 0.28 : (isSunset ? 0.42 : 0.55);
        if (this.fillLight) this.fillLight.intensity = isDay ? 0.22 : (isSunset ? 0.3 : 0.34);

        this.floodlightBeams.forEach(b => { b.visible = this.lightingMode !== 'day'; });
        this.floodlightSpots.forEach(s => { s.intensity = isDay ? 0 : (isSunset ? 0.5 : 0.85); });
    }

    buildGround() {
        const radius = 64;
        const segments = this._isLowPower ? 48 : 64;

        // High-res realistic broadcast mowed cricket outfield (checkered lawn stripes + turf micro-grain)
        const canvas = document.createElement('canvas');
        canvas.width = 1024;
        canvas.height = 1024;
        const ctx = canvas.getContext('2d');

        // Roughness/sheen variation map matching the mower direction
        const roughCanvas = document.createElement('canvas');
        roughCanvas.width = 512;
        roughCanvas.height = 512;
        const rCtx = roughCanvas.getContext('2d');
        rCtx.fillStyle = '#d4d4d4';
        rCtx.fillRect(0, 0, 512, 512);

        const cx = 512, cy = 512;
        ctx.fillStyle = '#1d6229';
        ctx.fillRect(0, 0, 1024, 1024);

        // Classic straight mowed lawn stripes (north-south along the pitch axis)
        const stripeCount = 26;
        const stripeW = 1024 / stripeCount;
        for (let i = 0; i < stripeCount; i++) {
            const isLight = i % 2 === 0;
            ctx.fillStyle = isLight ? '#237030' : '#185422';
            ctx.fillRect(i * stripeW, 0, stripeW, 1024);

            rCtx.fillStyle = isLight ? '#b8b8b8' : '#e0e0e0';
            rCtx.fillRect((i * stripeW) / 2, 0, stripeW / 2, 512);
        }

        // Subtle cross-cut east-west mowing pass for authentic TV checkerboard turf
        for (let j = 0; j < stripeCount; j++) {
            ctx.fillStyle = j % 2 === 0 ? 'rgba(255,255,255,0.032)' : 'rgba(0,0,0,0.042)';
            ctx.fillRect(0, j * stripeW, 1024, stripeW);
        }

        // Soft concentric mowed outfield ring around the 30-yard circle
        const infieldGrad = ctx.createRadialGradient(cx, cy, 20, cx, cy, 250);
        infieldGrad.addColorStop(0, 'rgba(60, 165, 72, 0.10)');
        infieldGrad.addColorStop(0.85, 'rgba(40, 130, 52, 0.05)');
        infieldGrad.addColorStop(1, 'rgba(0, 0, 0, 0)');
        ctx.fillStyle = infieldGrad;
        ctx.beginPath();
        ctx.arc(cx, cy, 250, 0, Math.PI * 2);
        ctx.fill();

        // Darken outer boundary fringe slightly for natural bowl shadow depth
        const edgeGrad = ctx.createRadialGradient(cx, cy, 340, cx, cy, 512);
        edgeGrad.addColorStop(0, 'rgba(0,0,0,0)');
        edgeGrad.addColorStop(1, 'rgba(5,20,10,0.34)');
        ctx.fillStyle = edgeGrad;
        ctx.fillRect(0, 0, 1024, 1024);

        // Fast micro grass blade grain noise
        const grassGrains = this._isLowPower ? 1000 : 2000;
        for (let n = 0; n < grassGrains; n++) {
            const nx = Math.random() * 1024;
            const ny = Math.random() * 1024;
            ctx.fillStyle = Math.random() > 0.5 ? 'rgba(180,235,170,0.035)' : 'rgba(8,30,12,0.045)';
            ctx.fillRect(nx, ny, 2, 2);
        }

        const texture = new THREE.CanvasTexture(canvas);
        const roughTexture = new THREE.CanvasTexture(roughCanvas);
        if (this.renderer && this.renderer.capabilities) {
            const aniso = Math.min(4, this.renderer.capabilities.getMaxAnisotropy());
            texture.anisotropy = aniso;
            roughTexture.anisotropy = aniso;
        }

        const groundGeom = new THREE.CylinderGeometry(radius, radius, 1.2, segments);
        const groundMat = new THREE.MeshStandardMaterial({
            map: texture,
            roughnessMap: roughTexture,
            roughness: 0.84,
            metalness: 0.05
        });

        const ground = new THREE.Mesh(groundGeom, groundMat);
        ground.position.y = -0.6;
        ground.receiveShadow = true;
        this.fieldGroup.add(ground);

        // Outer stadium apron (subtle manicured turf skirt + slate perimeter walkway)
        const turfSkirtGeom = new THREE.RingGeometry(55, 58.6, 96);
        turfSkirtGeom.rotateX(-Math.PI / 2);
        const turfSkirt = new THREE.Mesh(turfSkirtGeom, new THREE.MeshStandardMaterial({
            color: 0x16441e,
            roughness: 0.9,
            metalness: 0.02
        }));
        turfSkirt.position.y = -0.015;
        turfSkirt.receiveShadow = true;
        this.fieldGroup.add(turfSkirt);

        const apronGeom = new THREE.RingGeometry(58.6, 74, 96);
        apronGeom.rotateX(-Math.PI / 2);
        const apronMat = new THREE.MeshStandardMaterial({
            color: 0x1f2937,
            roughness: 0.88,
            metalness: 0.08
        });
        const apron = new THREE.Mesh(apronGeom, apronMat);
        apron.position.y = -0.02;
        apron.receiveShadow = true;
        this.fieldGroup.add(apron);

        // Authentic dashed white 30-yard fielding circle
        const dashMat = new THREE.MeshBasicMaterial({
            color: 0xf8fafc,
            side: THREE.DoubleSide,
            transparent: true,
            opacity: 0.72
        });
        const dashCount = 48;
        const dashGeom = new THREE.PlaneGeometry(1.15, 0.22);
        dashGeom.rotateX(-Math.PI / 2);
        for (let i = 0; i < dashCount; i++) {
            const a = (i / dashCount) * Math.PI * 2;
            const dash = new THREE.Mesh(dashGeom, dashMat);
            dash.position.set(Math.cos(a) * 30, 0.018, Math.sin(a) * 30);
            dash.rotation.y = -a + Math.PI / 2;
            this.fieldGroup.add(dash);
        }

        // Subtle crisp white boundary line painted just inside the cushions
        const bLineGeom = new THREE.RingGeometry(54.25, 54.45, 96);
        bLineGeom.rotateX(-Math.PI / 2);
        const bLine = new THREE.Mesh(bLineGeom, new THREE.MeshBasicMaterial({
            color: 0xffffff,
            side: THREE.DoubleSide,
            transparent: true,
            opacity: 0.55
        }));
        bLine.position.y = 0.016;
        this.fieldGroup.add(bLine);
    }

    buildPitch() {
        // Multi-strip central square (5 realistic turf/clay pitches like international grounds)
        const sideStripMat = new THREE.MeshStandardMaterial({
            color: 0x8f8a62,
            roughness: 0.94,
            metalness: 0.02
        });
        const sideStripGeom = new THREE.PlaneGeometry(3.2, 23.2);
        sideStripGeom.rotateX(-Math.PI / 2);
        [-8.2, -4.3, 4.3, 8.2].forEach((offsetX, idx) => {
            const mat = sideStripMat.clone();
            mat.color.setHex(idx === 1 || idx === 2 ? 0x9e956c : 0x738452);
            const s = new THREE.Mesh(sideStripGeom, mat);
            s.position.set(offsetX, 0.008, 0);
            s.receiveShadow = true;
            this.fieldGroup.add(s);
        });

        // High-detail procedural clay match pitch + bump texture
        const pCanvas = document.createElement('canvas');
        pCanvas.width = 512;
        pCanvas.height = 1024;
        const pCtx = pCanvas.getContext('2d');

        const bumpCanvas = document.createElement('canvas');
        bumpCanvas.width = 256;
        bumpCanvas.height = 512;
        const bCtx = bumpCanvas.getContext('2d');
        bCtx.fillStyle = '#808080';
        bCtx.fillRect(0, 0, 256, 512);

        const grad = pCtx.createLinearGradient(0, 0, 512, 0);
        grad.addColorStop(0, '#968058');
        grad.addColorStop(0.12, '#bda274');
        grad.addColorStop(0.5, '#d5ba8b');
        grad.addColorStop(0.88, '#bda274');
        grad.addColorStop(1, '#968058');
        pCtx.fillStyle = grad;
        pCtx.fillRect(0, 0, 512, 1024);

        // Subtle longitudinal rolling sheen
        for (let r = 0; r < 14; r++) {
            pCtx.fillStyle = r % 2 === 0 ? 'rgba(255,245,220,0.045)' : 'rgba(90,65,30,0.035)';
            pCtx.fillRect(r * (512 / 14), 0, 512 / 14, 1024);
        }

        // Fine clay cracks & dry soil patches
        const soilGrains = this._isLowPower ? 380 : 650;
        for (let i = 0; i < soilGrains; i++) {
            const x = Math.random() * 512;
            const y = Math.random() * 1024;
            const w = 1 + Math.random() * 4;
            const h = 3 + Math.random() * 14;
            pCtx.fillStyle = Math.random() > 0.48 ? 'rgba(85,60,32,0.09)' : 'rgba(250,238,205,0.07)';
            pCtx.fillRect(x, y, w, h);

            bCtx.fillStyle = Math.random() > 0.5 ? '#9c9c9c' : '#636363';
            bCtx.fillRect(x / 2, y / 2, w / 2 + 0.5, h / 2 + 0.5);
        }

        // Bowler follow-through & landing rough patches
        pCtx.fillStyle = 'rgba(105, 76, 42, 0.32)';
        pCtx.beginPath();
        pCtx.ellipse(150, 175, 42, 68, 0.08, 0, Math.PI * 2);
        pCtx.ellipse(362, 849, 42, 68, 0.08, 0, Math.PI * 2);
        pCtx.fill();

        // Good-length wear zone
        pCtx.fillStyle = 'rgba(130, 96, 56, 0.14)';
        pCtx.beginPath();
        pCtx.ellipse(256, 360, 88, 72, 0, 0, Math.PI * 2);
        pCtx.ellipse(256, 664, 88, 72, 0, 0, Math.PI * 2);
        pCtx.fill();

        // Popping crease chalk scuff
        pCtx.fillStyle = 'rgba(250, 246, 238, 0.18)';
        pCtx.fillRect(172, 854, 168, 42);
        pCtx.fillRect(172, 128, 168, 42);

        const pitchTexture = new THREE.CanvasTexture(pCanvas);
        const pitchBump = new THREE.CanvasTexture(bumpCanvas);

        // Main Match Pitch Strip
        const pitchGeom = new THREE.PlaneGeometry(3.8, 24.4);
        pitchGeom.rotateX(-Math.PI / 2);
        const pitchMat = new THREE.MeshStandardMaterial({
            map: pitchTexture,
            bumpMap: pitchBump,
            bumpScale: 0.035,
            roughness: 0.9,
            metalness: 0.03
        });
        const pitch = new THREE.Mesh(pitchGeom, pitchMat);
        pitch.position.y = 0.013;
        pitch.receiveShadow = true;
        this.fieldGroup.add(pitch);

        // Regulation Crease Markings
        const creaseMat = new THREE.MeshBasicMaterial({ color: this.colors.crease });
        const addLine = (w, len, x, z) => {
            const g = new THREE.PlaneGeometry(w, len);
            g.rotateX(-Math.PI / 2);
            const m = new THREE.Mesh(g, creaseMat);
            m.position.set(x, 0.02, z);
            this.fieldGroup.add(m);
        };

        // Striker End (z = +10.2) & Bowler End (z = -10.2)
        [1, -1].forEach(dir => {
            const stumpsZ = 10.2 * dir;
            const poppingZ = 9.0 * dir;
            addLine(3.2, 0.06, 0, stumpsZ);
            addLine(4.0, 0.075, 0, poppingZ);
            addLine(0.06, 2.4, -1.55, stumpsZ - (0.1 * dir));
            addLine(0.06, 2.4, 1.55, stumpsZ - (0.1 * dir));
            addLine(0.04, 1.2, -1.05, poppingZ + (0.6 * dir));
            addLine(0.04, 1.2, 1.05, poppingZ + (0.6 * dir));
        });
    }

    buildWickets() {
        const stumpRadius = 0.034;
        const stumpHeight = 0.82;
        const stumpGeom = new THREE.CylinderGeometry(stumpRadius, stumpRadius, stumpHeight, 12);
        const wicketMat = new THREE.MeshStandardMaterial({
            color: this.colors.wicket,
            roughness: 0.45,
            metalness: 0.1
        });

        const bailRadius = 0.017;
        const bailLength = 0.145;
        const bailGeom = new THREE.CylinderGeometry(bailRadius, bailRadius, bailLength, 10);
        bailGeom.rotateZ(Math.PI / 2);

        const setupEnd = (z, key) => {
            const group = new THREE.Group();
            const xOffsets = [-0.15, 0, 0.15];
            xOffsets.forEach(x => {
                const stump = new THREE.Mesh(stumpGeom, wicketMat.clone());
                stump.position.set(x, stumpHeight / 2, 0);
                stump.castShadow = true;
                if (key === 'striker') {
                    // Zing LED glow strip down the front face of each striker stump
                    const ledMat = new THREE.MeshBasicMaterial({
                        color: 0xf59e0b,
                        transparent: true,
                        opacity: 0.25
                    });
                    const led = new THREE.Mesh(new THREE.BoxGeometry(0.016, stumpHeight * 0.88, 0.016), ledMat);
                    led.position.set(0, 0, stumpRadius + 0.002);
                    stump.add(led);
                    this.stumpLedStrips.push(led);
                }
                group.add(stump);
                this.stumps[key].push(stump);
            });

            const bailOffsets = [-0.075, 0.075];
            bailOffsets.forEach(x => {
                const bailMat = new THREE.MeshStandardMaterial({
                    color: 0xfef08a,
                    emissive: 0xf59e0b,
                    emissiveIntensity: 0.25,
                    roughness: 0.3
                });
                const bail = new THREE.Mesh(bailGeom, bailMat);
                bail.position.set(x, stumpHeight + bailRadius, 0);
                group.add(bail);
                this.bails[key].push(bail);
            });

            group.position.set(0, 0, z);
            this.fieldGroup.add(group);

            if (key === 'striker') {
                this.strikerWicketsGroup = group;
            } else {
                this.bowlerWicketsGroup = group;
            }
        };

        setupEnd(10.2, 'striker');
        setupEnd(-10.2, 'bowler');
    }

    buildBoundaryAndStadium() {
        // Realistic Rounded Toblerone Boundary Rope Cushions
        const ropeCount = 60;
        const boundaryRadius = 55;
        const cushionGeom = new THREE.CylinderGeometry(0.26, 0.28, 5.7, 10);
        cushionGeom.rotateZ(Math.PI / 2);
        for (let i = 0; i < ropeCount; i++) {
            const a = (i / ropeCount) * Math.PI * 2;
            const cushionMat = new THREE.MeshStandardMaterial({
                color: i % 2 === 0 ? 0x1e40af : 0xe2e8f0,
                roughness: 0.42,
                metalness: 0.12
            });
            const cushion = new THREE.Mesh(cushionGeom, cushionMat);
            cushion.position.set(Math.cos(a) * boundaryRadius, 0.23, Math.sin(a) * boundaryRadius);
            cushion.rotation.y = -a + Math.PI / 2;
            cushion.castShadow = false;
            cushion.receiveShadow = true;
            this.fieldGroup.add(cushion);
        }

        // Team Dugouts (2 realistic glass-roofed benches outside boundary)
        [-1, 1].forEach((side) => {
            const dugout = new THREE.Group();
            const base = new THREE.Mesh(
                new THREE.BoxGeometry(10.5, 0.35, 3.2),
                new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.8 })
            );
            base.position.y = 0.18;
            dugout.add(base);

            const backWall = new THREE.Mesh(
                new THREE.BoxGeometry(10.5, 2.3, 0.25),
                new THREE.MeshStandardMaterial({ color: side < 0 ? 0x0f766e : 0x1d4ed8, roughness: 0.5 })
            );
            backWall.position.set(0, 1.3, 1.45);
            dugout.add(backWall);

            const canopy = new THREE.Mesh(
                new THREE.BoxGeometry(10.7, 0.14, 3.4),
                new THREE.MeshStandardMaterial({ color: 0x93c5fd, transparent: true, opacity: 0.38, roughness: 0.2, metalness: 0.3 })
            );
            canopy.position.set(0, 2.55, 0);
            dugout.add(canopy);

            const bench = new THREE.Mesh(
                new THREE.BoxGeometry(9.2, 0.45, 0.7),
                new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.7 })
            );
            bench.position.set(0, 0.58, 0.75);
            dugout.add(bench);

            dugout.position.set(side * 59.5, 0, -6);
            dugout.rotation.y = side * (Math.PI / 2);
            this.fieldGroup.add(dugout);
        });

        // Animated LED Perimeter Ad Boards
        this.ledCanvas = document.createElement('canvas');
        this.ledCanvas.width = 1024;
        this.ledCanvas.height = 128;
        this.ledCtx = this.ledCanvas.getContext('2d');
        this.ledTexture = new THREE.CanvasTexture(this.ledCanvas);
        this.ledTexture.wrapS = THREE.RepeatWrapping;
        this.ledTexture.wrapT = THREE.ClampToEdgeWrapping;
        this.drawLedPerimeterTexture('#15d17a');

        const adMat = new THREE.MeshStandardMaterial({
            map: this.ledTexture,
            emissiveMap: this.ledTexture,
            emissive: new THREE.Color(0xffffff),
            emissiveIntensity: 0.85,
            roughness: 0.3
        });

        const adBoardCount = 36;
        const adGeom = new THREE.BoxGeometry(9.2, 1.35, 0.28);
        for (let i = 0; i < adBoardCount; i++) {
            const angle = (i / adBoardCount) * Math.PI * 2;
            const r = 57.2;
            const ad = new THREE.Mesh(adGeom, adMat);
            ad.position.set(Math.cos(angle) * r, 0.72, Math.sin(angle) * r);
            ad.rotation.y = -angle + Math.PI / 2;
            this.fieldGroup.add(ad);
        }

        // Sightscreens (behind bowler & striker ends)
        const sightMat = new THREE.MeshStandardMaterial({ color: 0xf1f5f9, roughness: 0.5 });
        const frameMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.6, metalness: 0.4 });
        [-61.5, 61.5].forEach(zPos => {
            const screenGroup = new THREE.Group();
            const board = new THREE.Mesh(new THREE.BoxGeometry(16, 7.5, 0.5), sightMat);
            board.position.y = 4.2;
            board.castShadow = false;
            screenGroup.add(board);

            const frame = new THREE.Mesh(new THREE.BoxGeometry(16.6, 8.0, 0.35), frameMat);
            frame.position.set(0, 4.2, zPos < 0 ? -0.2 : 0.2);
            screenGroup.add(frame);

            screenGroup.position.set(0, 0, zPos);
            this.fieldGroup.add(screenGroup);
        });

        // Procedural Stepped Stadium Seating Texture (risers, concrete stairs, realistic seat clusters)
        const seatCanvas = document.createElement('canvas');
        seatCanvas.width = 1024;
        seatCanvas.height = 256;
        const sCtx = seatCanvas.getContext('2d');
        sCtx.fillStyle = '#0f1724';
        sCtx.fillRect(0, 0, 1024, 256);

        const rowCount = 16;
        const rowH = 256 / rowCount;
        const seatPalette = ['#1d4ed8', '#2563eb', '#1e3a8a', '#0284c7', '#e2e8f0', '#f59e0b', '#10b981', '#dc2626'];
        for (let r = 0; r < rowCount; r++) {
            // Concrete riser shadow
            sCtx.fillStyle = '#0b1220';
            sCtx.fillRect(0, r * rowH, 1024, rowH);
            sCtx.fillStyle = '#1f2d42';
            sCtx.fillRect(0, r * rowH, 1024, 3);

            // Individual seats / spectators
            for (let sx = 0; sx < 1024; sx += 8) {
                const isAisle = (sx % 128) < 12;
                if (isAisle) {
                    sCtx.fillStyle = '#475569';
                    sCtx.fillRect(sx, r * rowH + 3, 7, rowH - 3);
                } else {
                    const occupied = Math.random() > 0.22;
                    sCtx.fillStyle = occupied
                        ? seatPalette[Math.floor(Math.random() * seatPalette.length)]
                        : '#16243a';
                    sCtx.fillRect(sx + 1, r * rowH + 4, 6, rowH - 5);
                }
            }
        }
        const seatTex = new THREE.CanvasTexture(seatCanvas);
        seatTex.wrapS = THREE.RepeatWrapping;
        seatTex.wrapT = THREE.ClampToEdgeWrapping;
        seatTex.repeat.set(6, 1);

        // Multi-Tiered Stadium Bowl with textured seating risers
        const lowerTier = new THREE.Mesh(
            new THREE.CylinderGeometry(86, 68, 12, 64, 1, true),
            new THREE.MeshStandardMaterial({ map: seatTex, side: THREE.DoubleSide, roughness: 0.85, metalness: 0.05 })
        );
        lowerTier.position.y = 4.5;
        this.fieldGroup.add(lowerTier);

        const upperTier = new THREE.Mesh(
            new THREE.CylinderGeometry(102, 85, 13, 64, 1, true),
            new THREE.MeshStandardMaterial({ map: seatTex, side: THREE.DoubleSide, roughness: 0.85, metalness: 0.05 })
        );
        upperTier.position.y = 15.5;
        this.fieldGroup.add(upperTier);

        // Concrete Tier Fascia Deck + Subtle Green/White Broadcast Ribbon
        const fasciaRing = new THREE.Mesh(
            new THREE.TorusGeometry(85.4, 0.52, 10, 96),
            new THREE.MeshStandardMaterial({ color: 0xe2e8f0, roughness: 0.45, metalness: 0.25 })
        );
        fasciaRing.rotation.x = Math.PI / 2;
        fasciaRing.position.y = 10.2;
        this.fieldGroup.add(fasciaRing);

        const ledRibbon = new THREE.Mesh(
            new THREE.TorusGeometry(85.15, 0.16, 8, 96),
            new THREE.MeshBasicMaterial({ color: 0x15d17a, transparent: true, opacity: 0.72 })
        );
        ledRibbon.rotation.x = Math.PI / 2;
        ledRibbon.position.y = 9.7;
        this.fieldGroup.add(ledRibbon);

        // Cantilevered Steel Roof Trusses & Outer Columns (24 around bowl)
        const trussMat = new THREE.MeshStandardMaterial({ color: 0xcbd5e1, roughness: 0.35, metalness: 0.72 });
        const pillarGeom = new THREE.CylinderGeometry(0.42, 0.52, 24.5, 8);
        const beamGeom = new THREE.BoxGeometry(0.55, 0.75, 29);
        for (let i = 0; i < 24; i++) {
            const a = (i / 24) * Math.PI * 2;
            const colGroup = new THREE.Group();
            const pillar = new THREE.Mesh(pillarGeom, trussMat);
            pillar.position.set(103, 12.25, 0);
            colGroup.add(pillar);

            const truss = new THREE.Mesh(beamGeom, trussMat);
            truss.position.set(91, 24.1, 0);
            truss.rotation.y = Math.PI / 2;
            colGroup.add(truss);

            colGroup.rotation.y = a;
            this.fieldGroup.add(colGroup);
        }

        // Tension-Fabric White/Silver Stadium Canopy Roof + Inner Light Ring
        const roofGeom = new THREE.RingGeometry(77, 105, 72);
        roofGeom.rotateX(Math.PI / 2);
        const roofMat = new THREE.MeshStandardMaterial({
            color: 0xdbe4ee,
            side: THREE.DoubleSide,
            roughness: 0.42,
            metalness: 0.28
        });
        const roof = new THREE.Mesh(roofGeom, roofMat);
        roof.position.y = 24.5;
        this.fieldGroup.add(roof);

        const roofLightRing = new THREE.Mesh(
            new THREE.TorusGeometry(77.2, 0.22, 8, 96),
            new THREE.MeshBasicMaterial({ color: 0xf0f9ff, transparent: true, opacity: 0.7 })
        );
        roofLightRing.rotation.x = Math.PI / 2;
        roofLightRing.position.y = 24.1;
        this.fieldGroup.add(roofLightRing);

        // Stadium Crowd Points (2,400 spectators in stands)
        const crowdCount = (this.options.isMini || this._isLowPower) ? 550 : 1200;
        const crowdPositions = new Float32Array(crowdCount * 3);
        const crowdColors = new Float32Array(crowdCount * 3);
        const palette = [
            new THREE.Color(0xffb703),
            new THREE.Color(0x00d4ff),
            new THREE.Color(0x15d17a),
            new THREE.Color(0xf43f5e),
            new THREE.Color(0xe2e8f0)
        ];

        for (let i = 0; i < crowdCount; i++) {
            const angle = Math.random() * Math.PI * 2;
            const isUpper = Math.random() > 0.5;
            const t = Math.random();
            const r = isUpper ? (85.5 + t * 14.5) : (68.5 + t * 15.5);
            const y = isUpper ? (10.5 + t * 10.5) : (1.2 + t * 8.8);
            crowdPositions[i * 3] = Math.cos(angle) * r;
            crowdPositions[i * 3 + 1] = y;
            crowdPositions[i * 3 + 2] = Math.sin(angle) * r;

            const c = palette[Math.floor(Math.random() * palette.length)];
            crowdColors[i * 3] = c.r;
            crowdColors[i * 3 + 1] = c.g;
            crowdColors[i * 3 + 2] = c.b;
        }

        const crowdGeom = new THREE.BufferGeometry();
        crowdGeom.setAttribute('position', new THREE.BufferAttribute(crowdPositions, 3));
        crowdGeom.setAttribute('color', new THREE.BufferAttribute(crowdColors, 3));
        const crowdMat = new THREE.PointsMaterial({
            size: this.options.isMini ? 0.9 : 0.75,
            vertexColors: true,
            transparent: true,
            opacity: 0.85
        });
        const crowd = new THREE.Points(crowdGeom, crowdMat);
        this.fieldGroup.add(crowd);

        // 4 Stadium Floodlight Towers with Volumetric Beams
        const towerGeom = new THREE.CylinderGeometry(0.7, 1.35, 42, 10);
        const towerMat = new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.75, roughness: 0.25 });
        const headMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, metalness: 0.6 });
        const glowMat = new THREE.MeshBasicMaterial({ color: 0xf8fafc });

        const lightTowers = [
            { x: -64, z: -64 },
            { x: 64, z: -64 },
            { x: -64, z: 64 },
            { x: 64, z: 64 }
        ];

        lightTowers.forEach(t => {
            const towerGroup = new THREE.Group();
            const angleToCenter = Math.atan2(-t.x, -t.z);

            const pole = new THREE.Mesh(towerGeom, towerMat);
            pole.position.y = 21;
            towerGroup.add(pole);

            const headGroup = new THREE.Group();
            headGroup.position.set(0, 42, 0);
            headGroup.rotation.y = angleToCenter;

            const bank = new THREE.Mesh(new THREE.BoxGeometry(9.5, 4.2, 0.7), headMat);
            headGroup.add(bank);

            // Lamp grid
            const bulbGeom = new THREE.SphereGeometry(0.32, 6, 6);
            for (let row = -1; row <= 1; row++) {
                for (let col = -3; col <= 3; col++) {
                    const bulb = new THREE.Mesh(bulbGeom, glowMat);
                    bulb.position.set(col * 1.15, row * 1.0, 0.4);
                    headGroup.add(bulb);
                }
            }

            // Soft Floodlight Bloom Halo Sprite (realistic TV broadcast lens glow)
            if (!this.options.isMini) {
                const haloCanvas = document.createElement('canvas');
                haloCanvas.width = 128;
                haloCanvas.height = 128;
                const hCtx = haloCanvas.getContext('2d');
                const hg = hCtx.createRadialGradient(64, 64, 4, 64, 64, 64);
                hg.addColorStop(0, 'rgba(255, 255, 245, 0.95)');
                hg.addColorStop(0.28, 'rgba(219, 234, 254, 0.48)');
                hg.addColorStop(1, 'rgba(186, 230, 253, 0)');
                hCtx.fillStyle = hg;
                hCtx.fillRect(0, 0, 128, 128);
                const haloTex = new THREE.CanvasTexture(haloCanvas);
                const haloMat = new THREE.SpriteMaterial({
                    map: haloTex,
                    transparent: true,
                    depthWrite: false,
                    blending: THREE.AdditiveBlending,
                    opacity: 0.85
                });
                const halo = new THREE.Sprite(haloMat);
                halo.position.set(0, 0, 1.4);
                halo.scale.set(22, 16, 1);
                halo.visible = (this.lightingMode === 'night');
                headGroup.add(halo);
                this.floodlightBeams.push(halo);
            }

            // Volumetric beam cone aimed toward pitch
            if (!this.options.isMini) {
                const beamGeom = new THREE.ConeGeometry(28, 78, 24, 1, true);
                beamGeom.translate(0, -39, 0);
                beamGeom.rotateX(-Math.PI / 3.2);
                const beamMat = new THREE.MeshBasicMaterial({
                    color: 0xe0f2fe,
                    transparent: true,
                    opacity: 0.045,
                    side: THREE.DoubleSide,
                    depthWrite: false,
                    blending: THREE.AdditiveBlending
                });
                const beam = new THREE.Mesh(beamGeom, beamMat);
                beam.visible = (this.lightingMode === 'night');
                headGroup.add(beam);
                this.floodlightBeams.push(beam);
            }

            towerGroup.add(headGroup);
            towerGroup.position.set(t.x, 0, t.z);
            this.fieldGroup.add(towerGroup);
        });
    }

    buildJumbotronScoreboard() {
        // Giant 3D Stadium LED Jumbotron mounted behind the bowler-end stands
        this.jumbotronCanvas = document.createElement('canvas');
        this.jumbotronCanvas.width = 1024;
        this.jumbotronCanvas.height = 512;
        this.jumbotronCtx = this.jumbotronCanvas.getContext('2d');
        this.jumbotronTexture = new THREE.CanvasTexture(this.jumbotronCanvas);

        const jGroup = new THREE.Group();

        // Support pillars
        const legMat = new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.8, roughness: 0.3 });
        [-10, 10].forEach(lx => {
            const leg = new THREE.Mesh(new THREE.CylinderGeometry(0.6, 0.8, 22, 8), legMat);
            leg.position.set(lx, 11, -1.2);
            jGroup.add(leg);
        });

        // Outer metallic casing
        const frame = new THREE.Mesh(
            new THREE.BoxGeometry(30, 15.5, 1.4),
            new THREE.MeshStandardMaterial({ color: 0x0b1220, metalness: 0.65, roughness: 0.35 })
        );
        frame.position.set(0, 26, 0);
        jGroup.add(frame);

        // Glowing border trim
        const trim = new THREE.Mesh(
            new THREE.BoxGeometry(30.4, 15.9, 1.1),
            new THREE.MeshBasicMaterial({ color: 0x15d17a, transparent: true, opacity: 0.55 })
        );
        trim.position.set(0, 26, -0.1);
        jGroup.add(trim);

        // Screen face
        const screen = new THREE.Mesh(
            new THREE.PlaneGeometry(28.4, 14.2),
            new THREE.MeshBasicMaterial({ map: this.jumbotronTexture })
        );
        screen.position.set(0, 26, 0.75);
        jGroup.add(screen);

        // Place at far end facing pitch
        jGroup.position.set(0, 0, -76);
        this.fieldGroup.add(jGroup);

        // Initial render on Jumbotron
        this.renderJumbotronTexture(null);
    }

    renderJumbotronTexture(data) {
        if (!this.jumbotronCtx) return;
        const ctx = this.jumbotronCtx;
        const w = 1024, h = 512;

        // Background gradient
        const bg = ctx.createLinearGradient(0, 0, w, h);
        bg.addColorStop(0, '#07131a');
        bg.addColorStop(0.5, '#0c202c');
        bg.addColorStop(1, '#07131a');
        ctx.fillStyle = bg;
        ctx.fillRect(0, 0, w, h);

        // Header bar
        ctx.fillStyle = '#15d17a';
        ctx.fillRect(0, 0, w, 58);
        ctx.fillStyle = '#04140c';
        ctx.font = 'bold 28px Outfit, Arial, sans-serif';
        ctx.textAlign = 'left';
        const matchTitle = data?.match_name ? data.match_name.toUpperCase() : 'CRICKET POINTS • LIVE 3D ARENA';
        ctx.fillText(matchTitle.slice(0, 38), 32, 39);

        ctx.textAlign = 'right';
        const statusTxt = data?.status ? data.status.toUpperCase() : 'LIVE STADIUM';
        ctx.fillText(`● ${statusTxt}`, w - 32, 39);

        // Batting Team + Big Score
        const teamName = data?.batting_team?.name ? data.batting_team.name.toUpperCase() : 'BATTING XI';
        const totalRuns = data?.score?.total_runs ?? 0;
        const wickets = data?.score?.wickets ?? 0;
        const overs = data?.score?.overs ?? '0.0';
        const crr = data?.score?.run_rate !== undefined ? Number(data.score.run_rate).toFixed(2) : '0.00';

        ctx.textAlign = 'left';
        ctx.fillStyle = '#94a3b8';
        ctx.font = 'bold 24px Outfit, Arial, sans-serif';
        ctx.fillText(teamName, 36, 112);

        ctx.fillStyle = '#ffffff';
        ctx.font = '900 116px Outfit, Arial, sans-serif';
        ctx.fillText(`${totalRuns}/${wickets}`, 36, 224);

        // Overs & CRR pill
        ctx.fillStyle = '#15d17a';
        ctx.font = 'bold 34px Outfit, Arial, sans-serif';
        ctx.fillText(`OVERS ${overs}`, 36, 280);
        ctx.fillStyle = '#00d4ff';
        ctx.fillText(`CRR ${crr}`, 300, 280);

        if (data?.score?.target !== null && data?.score?.target !== undefined) {
            ctx.fillStyle = '#ffb703';
            ctx.font = 'bold 28px Outfit, Arial, sans-serif';
            ctx.fillText(`TARGET ${data.score.target} • NEED ${data.score.runs_needed}`, 36, 326);
        }

        // Right-side Striker / Non-Striker / Bowler panel
        ctx.fillStyle = 'rgba(255,255,255,0.06)';
        ctx.fillRect(520, 88, 472, 255);
        ctx.strokeStyle = 'rgba(21,209,122,0.35)';
        ctx.lineWidth = 2;
        ctx.strokeRect(520, 88, 472, 255);

        const sName = data?.next_striker?.name || 'Striker';
        const sRuns = data?.next_striker?.runs ?? 0;
        const sBalls = data?.next_striker?.balls ?? 0;
        const nsName = data?.non_striker?.name || 'Non-Striker';
        const nsRuns = data?.non_striker?.runs ?? 0;
        const nsBalls = data?.non_striker?.balls ?? 0;
        const bName = data?.bowler?.name || 'Bowler';
        const bOvers = data?.bowler?.overs || '0.0';
        const bWkts = data?.bowler?.wickets ?? 0;

        ctx.textAlign = 'left';
        ctx.fillStyle = '#ffb703';
        ctx.font = 'bold 28px Outfit, Arial, sans-serif';
        ctx.fillText(`★ ${sName.slice(0, 18)}`, 542, 138);
        ctx.textAlign = 'right';
        ctx.fillStyle = '#ffffff';
        ctx.fillText(`${sRuns} (${sBalls})`, 968, 138);

        ctx.textAlign = 'left';
        ctx.fillStyle = '#cbd5e1';
        ctx.font = '600 26px Outfit, Arial, sans-serif';
        ctx.fillText(`  ${nsName.slice(0, 18)}`, 542, 195);
        ctx.textAlign = 'right';
        ctx.fillText(`${nsRuns} (${nsBalls})`, 968, 195);

        ctx.strokeStyle = 'rgba(255,255,255,0.12)';
        ctx.beginPath();
        ctx.moveTo(540, 225);
        ctx.lineTo(970, 225);
        ctx.stroke();

        ctx.textAlign = 'left';
        ctx.fillStyle = '#00d4ff';
        ctx.font = 'bold 26px Outfit, Arial, sans-serif';
        ctx.fillText(`⚡ ${bName.slice(0, 18)}`, 542, 275);
        ctx.textAlign = 'right';
        ctx.fillStyle = '#ffffff';
        ctx.fillText(`${bWkts}W • ${bOvers} ov`, 968, 275);

        // Bottom strip: Last 6 balls
        ctx.fillStyle = 'rgba(0,0,0,0.45)';
        ctx.fillRect(0, 382, w, 130);
        ctx.textAlign = 'left';
        ctx.fillStyle = '#94a3b8';
        ctx.font = 'bold 24px Outfit, Arial, sans-serif';
        ctx.fillText('THIS OVER / LAST 6:', 36, 456);

        const balls = data?.last_six_balls || [];
        balls.slice(-6).forEach((b, idx) => {
            const bx = 365 + idx * 96;
            const by = 446;
            ctx.beginPath();
            ctx.arc(bx, by, 32, 0, Math.PI * 2);
            if (b.is_wicket) ctx.fillStyle = '#ef4444';
            else if (b.runs === 6) ctx.fillStyle = '#ec4899';
            else if (b.runs === 4) ctx.fillStyle = '#f59e0b';
            else if (b.runs > 0) ctx.fillStyle = '#0ea5e9';
            else ctx.fillStyle = '#334155';
            ctx.fill();

            ctx.fillStyle = '#ffffff';
            ctx.font = 'bold 26px Outfit, Arial, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(String(b.display ?? b.runs ?? '0'), bx, by + 9);
        });

        this.jumbotronTexture.needsUpdate = true;
    }

    drawLedPerimeterTexture(accentHex = '#15d17a', bannerText = 'CRICKET POINTS 3D  •  LIVE STADIUM ARENA  •  FANTASY & BALL-BY-BALL  •  ') {
        if (!this.ledCtx) return;
        const ctx = this.ledCtx;
        ctx.fillStyle = '#07111a';
        ctx.fillRect(0, 0, 1024, 128);

        ctx.fillStyle = accentHex;
        ctx.fillRect(0, 0, 1024, 10);
        ctx.fillRect(0, 118, 1024, 10);

        ctx.font = '900 50px Outfit, Arial, sans-serif';
        ctx.fillStyle = accentHex;
        ctx.textAlign = 'left';
        ctx.fillText(bannerText, 20, 82);
        this.ledTexture.needsUpdate = true;
    }

    buildBall() {
        // Textured Cricket Ball with Seam
        const bCanvas = document.createElement('canvas');
        bCanvas.width = 128;
        bCanvas.height = 128;
        const bCtx = bCanvas.getContext('2d');
        bCtx.fillStyle = '#ffffff';
        bCtx.fillRect(0, 0, 128, 128);
        bCtx.strokeStyle = '#dc2626';
        bCtx.lineWidth = 6;
        bCtx.setLineDash([6, 4]);
        bCtx.beginPath();
        bCtx.moveTo(0, 64);
        bCtx.lineTo(128, 64);
        bCtx.stroke();

        const ballGeom = new THREE.SphereGeometry(0.14, 18, 18);
        const ballMat = new THREE.MeshStandardMaterial({
            map: new THREE.CanvasTexture(bCanvas),
            color: 0xffffff,
            emissive: 0xffffff,
            emissiveIntensity: 0.35,
            roughness: 0.25,
            metalness: 0.1
        });
        this.ball = new THREE.Mesh(ballGeom, ballMat);
        this.ball.position.set(0, -5, 0);
        this.ball.castShadow = true;

        // Soft additive broadcast corona glow around the ball in flight
        const cCanvas = document.createElement('canvas');
        cCanvas.width = 128;
        cCanvas.height = 128;
        const cCtx = cCanvas.getContext('2d');
        const cGrad = cCtx.createRadialGradient(64, 64, 4, 64, 64, 62);
        cGrad.addColorStop(0, 'rgba(255,255,255,0.95)');
        cGrad.addColorStop(0.28, 'rgba(56,189,248,0.55)');
        cGrad.addColorStop(0.6, 'rgba(21,209,122,0.18)');
        cGrad.addColorStop(1, 'rgba(0,0,0,0)');
        cCtx.fillStyle = cGrad;
        cCtx.fillRect(0, 0, 128, 128);

        this.ballCorona = new THREE.Sprite(new THREE.SpriteMaterial({
            map: new THREE.CanvasTexture(cCanvas),
            transparent: true,
            depthWrite: false,
            blending: THREE.AdditiveBlending,
            opacity: 0.85
        }));
        this.ballCorona.scale.set(1.25, 1.25, 1);
        this.ball.add(this.ballCorona);

        if (!this.options.isMini && !this._isLowPower) {
            this.ballLight = new THREE.PointLight(0xffffff, 1.1, 14, 2);
            this.ballLight.visible = false;
            this.ball.add(this.ballLight);
        }

        this.fieldGroup.add(this.ball);
    }

    buildUmpires() {
        this.umpires = [];
        const createUmpire = (x, z, rotY) => {
            const g = new THREE.Group();
            const trouserMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.75 });
            const coatMat = new THREE.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.55 });
            const skinMat = new THREE.MeshStandardMaterial({ color: 0xd9a077, roughness: 0.7 });
            const hatMat = new THREE.MeshStandardMaterial({ color: 0xf1f5f9, roughness: 0.6 });

            const leftLeg = new THREE.Mesh(new THREE.CylinderGeometry(0.11, 0.095, 0.85, 8), trouserMat);
            leftLeg.position.set(-0.12, 0.425, 0);
            leftLeg.castShadow = true;
            g.add(leftLeg);

            const rightLeg = new THREE.Mesh(new THREE.CylinderGeometry(0.11, 0.095, 0.85, 8), trouserMat);
            rightLeg.position.set(0.12, 0.425, 0);
            rightLeg.castShadow = true;
            g.add(rightLeg);

            const torso = new THREE.Mesh(new THREE.CylinderGeometry(0.24, 0.2, 0.78, 10), coatMat);
            torso.position.y = 1.24;
            torso.castShadow = true;
            g.add(torso);

            const head = new THREE.Mesh(new THREE.SphereGeometry(0.16, 12, 10), skinMat);
            head.position.y = 1.78;
            head.castShadow = true;
            g.add(head);

            // Classic wide-brim umpire sun hat
            const hatBrim = new THREE.Mesh(new THREE.CylinderGeometry(0.32, 0.34, 0.04, 14), hatMat);
            hatBrim.position.y = 1.91;
            g.add(hatBrim);
            const hatCrown = new THREE.Mesh(new THREE.CylinderGeometry(0.15, 0.17, 0.14, 12), hatMat);
            hatCrown.position.y = 1.98;
            g.add(hatCrown);

            // Articulated arms for official signals (SIX / FOUR / OUT / WIDE)
            const makeArm = (side) => {
                const armGrp = new THREE.Group();
                armGrp.position.set(side * 0.28, 1.54, 0);
                const armMesh = new THREE.Mesh(new THREE.CylinderGeometry(0.065, 0.055, 0.62, 8), coatMat);
                armMesh.position.y = -0.3;
                armGrp.add(armMesh);
                g.add(armGrp);
                return armGrp;
            };
            const leftArm = makeArm(-1);
            const rightArm = makeArm(1);

            g.position.set(x, 0, z);
            g.rotation.y = rotY;
            this.fieldGroup.add(g);
            this.umpires.push({ group: g, leftArm, rightArm });
        };

        // Main bowler-end umpire & square-leg umpire
        createUmpire(0, -13.2, 0);
        createUmpire(15.5, 9.2, -Math.PI / 2);
    }

    signalUmpire(signal) {
        if (!this.umpires || !this.umpires.length) return;
        const main = this.umpires[0];
        gsap.killTweensOf(main.leftArm.rotation);
        gsap.killTweensOf(main.rightArm.rotation);
        const reset = () => {
            gsap.to(main.leftArm.rotation, { x: 0, z: 0, duration: 0.35, delay: 1.8 });
            gsap.to(main.rightArm.rotation, { x: 0, z: 0, duration: 0.35, delay: 1.8 });
        };
        if (signal === 'six') {
            gsap.to(main.leftArm.rotation, { z: -Math.PI + 0.12, duration: 0.28, ease: 'back.out(1.6)' });
            gsap.to(main.rightArm.rotation, { z: Math.PI - 0.12, duration: 0.28, ease: 'back.out(1.6)', onComplete: reset });
        } else if (signal === 'out') {
            gsap.to(main.rightArm.rotation, { z: Math.PI - 0.1, duration: 0.24, ease: 'back.out(2)', onComplete: reset });
        } else if (signal === 'wide') {
            gsap.to(main.leftArm.rotation, { z: -Math.PI / 2, duration: 0.25 });
            gsap.to(main.rightArm.rotation, { z: Math.PI / 2, duration: 0.25, onComplete: reset });
        } else if (signal === 'four') {
            gsap.to(main.rightArm.rotation, { z: Math.PI / 2, duration: 0.2 });
            gsap.to(main.rightArm.rotation, { x: 0.55, duration: 0.18, yoyo: true, repeat: 3, delay: 0.2, onComplete: reset });
        }
    }

    triggerCameraShake(intensity = 0.35, duration = 0.32) {
        if (!this.camera || this.options.isMini || this.currentCameraView === 'drone') return;
        const origX = this.camera.position.x;
        const origY = this.camera.position.y;
        const steps = 6;
        const stepDur = duration / steps;
        const tl = gsap.timeline();
        for (let i = 0; i < steps - 1; i++) {
            const fade = 1 - (i / steps);
            tl.to(this.camera.position, {
                x: origX + (Math.random() - 0.5) * 2 * intensity * fade,
                y: origY + (Math.random() - 0.5) * 1.4 * intensity * fade,
                duration: stepDur,
                ease: 'power1.inOut'
            });
        }
        tl.to(this.camera.position, { x: origX, y: origY, duration: stepDur });
    }

    spawnSpeedReadout() {
        const kmh = (122 + Math.random() * 24).toFixed(1);
        this.spawn3DScoreSprite(`${kmh} km/h`, '#38bdf8', 2.1, 2.3, -9.2);
    }

    setupInitialPlayers() {
        this.createPlayerMesh('striker', 0, 9.2, 'Striker', 'striker', '★');
        this.createPlayerMesh('nonStriker', -1.1, -9.2, 'Non-Striker', 'striker', 'NS');

        const preset = this.fieldPresets[this.fieldSetup];
        Object.keys(preset).forEach(key => {
            const info = preset[key];
            this.createPlayerMesh(key, info.x, info.z, info.name, info.role, info.short);
        });
    }

    createPlayerMesh(id, x, z, labelName, role, shortCode = '') {
        const group = new THREE.Group();
        group.userData = { playerId: id, role, baseName: labelName };

        const isBatting = (role === 'striker');
        const isKeeper = (role === 'keeper');
        const isBowler = (role === 'bowler');

        const jerseyColor = isBatting
            ? this.colors.battingTeam
            : (isKeeper ? this.colors.keeperTeam : this.colors.bowlingTeam);
        const pantsColor = isBatting ? 0x1e293b : 0x0f172a;

        // 1. Ground Halo Ring under player feet
        const haloRadius = (id === 'striker' || id === 'bowler') ? 0.95 : 0.72;
        const haloGeom = new THREE.RingGeometry(haloRadius - 0.12, haloRadius, 28);
        haloGeom.rotateX(-Math.PI / 2);
        const haloMat = new THREE.MeshBasicMaterial({
            color: jerseyColor,
            side: THREE.DoubleSide,
            transparent: true,
            opacity: (id === 'striker' || id === 'bowler') ? 0.85 : 0.45
        });
        const halo = new THREE.Mesh(haloGeom, haloMat);
        halo.position.y = 0.025;
        group.add(halo);

        // Body pivot for idle crouch / breathing
        const bodyGroup = new THREE.Group();
        group.add(bodyGroup);

        // 2. Legs + Shoes + Batting Pads
        const legGeom = new THREE.CylinderGeometry(0.11, 0.09, 0.78, 8);
        const legMat = new THREE.MeshStandardMaterial({ color: pantsColor, roughness: 0.65 });
        const shoeGeom = new THREE.BoxGeometry(0.16, 0.1, 0.28);
        const shoeMat = new THREE.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.4 });
        const padGeom = new THREE.BoxGeometry(0.17, 0.56, 0.18);
        const padMat = new THREE.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.35 });

        const leftLeg = new THREE.Group();
        leftLeg.position.set(-0.16, 0.78, 0);
        const lMesh = new THREE.Mesh(legGeom, legMat);
        lMesh.position.y = -0.39;
        lMesh.castShadow = true;
        leftLeg.add(lMesh);
        const lShoe = new THREE.Mesh(shoeGeom, shoeMat);
        lShoe.position.set(0, -0.74, 0.05);
        leftLeg.add(lShoe);
        if (isBatting) {
            const lPad = new THREE.Mesh(padGeom, padMat);
            lPad.position.set(0, -0.45, 0.06);
            leftLeg.add(lPad);
        }
        bodyGroup.add(leftLeg);

        const rightLeg = new THREE.Group();
        rightLeg.position.set(0.16, 0.78, 0);
        const rMesh = new THREE.Mesh(legGeom, legMat);
        rMesh.position.y = -0.39;
        rMesh.castShadow = true;
        rightLeg.add(rMesh);
        const rShoe = new THREE.Mesh(shoeGeom, shoeMat);
        rShoe.position.set(0, -0.74, 0.05);
        rightLeg.add(rShoe);
        if (isBatting) {
            const rPad = new THREE.Mesh(padGeom, padMat);
            rPad.position.set(0, -0.45, 0.06);
            rightLeg.add(rPad);
        }
        bodyGroup.add(rightLeg);

        // 3. Athletic Torso Jersey
        const torsoGeom = new THREE.CylinderGeometry(0.28, 0.22, 0.68, 10);
        const torsoMat = new THREE.MeshStandardMaterial({
            color: jerseyColor,
            roughness: 0.45,
            metalness: 0.12
        });
        const torso = new THREE.Mesh(torsoGeom, torsoMat);
        torso.position.y = 1.12;
        torso.castShadow = true;
        bodyGroup.add(torso);

        // Chest stripe accent
        const stripeGeom = new THREE.CylinderGeometry(0.285, 0.255, 0.14, 10);
        const stripeMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.4 });
        const stripe = new THREE.Mesh(stripeGeom, stripeMat);
        stripe.position.y = 1.24;
        bodyGroup.add(stripe);

        // Jersey Number Badge on Player Back
        const jCanvas = document.createElement('canvas');
        jCanvas.width = 128;
        jCanvas.height = 128;
        const jCtx = jCanvas.getContext('2d');
        jCtx.clearRect(0, 0, 128, 128);
        jCtx.fillStyle = isBatting ? '#0f172a' : '#ffffff';
        jCtx.font = 'bold 74px system-ui, Arial, sans-serif';
        jCtx.textAlign = 'center';
        jCtx.textBaseline = 'middle';
        const numMap = { striker: '18', nonStriker: '45', bowler: '93', keeper: '07' };
        const fallbackNum = String(((String(id).charCodeAt(0) * 7 + String(id).length * 11) % 89) + 10);
        jCtx.fillText(numMap[id] || fallbackNum, 64, 68);
        const jTex = new THREE.CanvasTexture(jCanvas);
        const jPlane = new THREE.Mesh(
            new THREE.PlaneGeometry(0.3, 0.3),
            new THREE.MeshBasicMaterial({ map: jTex, transparent: true, depthWrite: false })
        );
        jPlane.position.set(0, 1.12, -0.27);
        jPlane.rotation.y = Math.PI;
        bodyGroup.add(jPlane);

        // 4. Head + Helmet / Cap
        const headGroup = new THREE.Group();
        headGroup.position.y = 1.66;
        const head = new THREE.Mesh(
            new THREE.SphereGeometry(0.2, 12, 12),
            new THREE.MeshStandardMaterial({ color: 0xe6b89c, roughness: 0.65 })
        );
        head.castShadow = true;
        headGroup.add(head);

        if (isBatting || isKeeper) {
            // Protective Helmet + Visor + Grille
            const helmetColor = isBatting ? 0x0f172a : 0x064e3b;
            const helmet = new THREE.Mesh(
                new THREE.SphereGeometry(0.225, 12, 10, 0, Math.PI * 2, 0, Math.PI * 0.62),
                new THREE.MeshStandardMaterial({ color: helmetColor, roughness: 0.3, metalness: 0.35 })
            );
            helmet.position.y = 0.03;
            headGroup.add(helmet);

            const peak = new THREE.Mesh(
                new THREE.BoxGeometry(0.22, 0.03, 0.16),
                new THREE.MeshStandardMaterial({ color: helmetColor, roughness: 0.3 })
            );
            peak.position.set(0, 0.05, 0.2);
            headGroup.add(peak);

            const grille = new THREE.Mesh(
                new THREE.TorusGeometry(0.15, 0.012, 6, 12, Math.PI),
                new THREE.MeshStandardMaterial({ color: 0xcbd5e1, metalness: 0.8, roughness: 0.2 })
            );
            grille.position.set(0, -0.05, 0.14);
            grille.rotation.x = Math.PI / 6;
            headGroup.add(grille);
        } else {
            // Cricket Cap
            const cap = new THREE.Mesh(
                new THREE.SphereGeometry(0.21, 10, 8, 0, Math.PI * 2, 0, Math.PI * 0.5),
                new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.5 })
            );
            cap.position.y = 0.03;
            headGroup.add(cap);
            const brim = new THREE.Mesh(
                new THREE.BoxGeometry(0.2, 0.025, 0.14),
                new THREE.MeshStandardMaterial({ color: jerseyColor, roughness: 0.5 })
            );
            brim.position.set(0, 0.04, 0.18);
            headGroup.add(brim);
        }
        bodyGroup.add(headGroup);

        // 5. Arms + Bat / Gloves
        const armGeom = new THREE.CylinderGeometry(0.075, 0.065, 0.56, 8);
        const leftArmGroup = new THREE.Group();
        leftArmGroup.position.set(-0.34, 1.38, 0);
        const lArmMesh = new THREE.Mesh(armGeom, torsoMat);
        lArmMesh.position.y = -0.25;
        lArmMesh.castShadow = true;
        leftArmGroup.add(lArmMesh);
        bodyGroup.add(leftArmGroup);

        const rightArmGroup = new THREE.Group();
        rightArmGroup.position.set(0.34, 1.38, 0);
        const rArmMesh = new THREE.Mesh(armGeom, torsoMat);
        rArmMesh.position.y = -0.25;
        rArmMesh.castShadow = true;
        rightArmGroup.add(rArmMesh);
        bodyGroup.add(rightArmGroup);

        if (id === 'striker' || id === 'nonStriker') {
            // Detailed Cricket Bat (Willow blade + grip handle)
            const batGroup = new THREE.Group();
            const blade = new THREE.Mesh(
                new THREE.BoxGeometry(0.14, 0.72, 0.05),
                new THREE.MeshStandardMaterial({ color: 0xdeb887, roughness: 0.5 })
            );
            blade.position.y = -0.52;
            blade.castShadow = true;
            batGroup.add(blade);

            const handle = new THREE.Mesh(
                new THREE.CylinderGeometry(0.025, 0.028, 0.28, 8),
                new THREE.MeshStandardMaterial({ color: 0x15d17a, roughness: 0.7 })
            );
            handle.position.y = -0.08;
            batGroup.add(handle);

            if (id === 'striker') {
                batGroup.position.set(0.22, 0.96, 0.34);
                batGroup.rotation.set(0.35, -0.2, -0.35);
                bodyGroup.add(batGroup);
                this.batMesh = batGroup;

                leftArmGroup.rotation.set(-0.6, 0, -0.35);
                rightArmGroup.rotation.set(-0.55, 0, 0.3);
            } else {
                batGroup.position.set(0.32, 0.85, 0.18);
                batGroup.rotation.set(0.15, 0, -0.15);
                bodyGroup.add(batGroup);
                this.nonStrikerBatMesh = batGroup;
                leftArmGroup.rotation.set(-0.15, 0, -0.1);
                rightArmGroup.rotation.set(-0.35, 0, 0.15);
            }
        } else if (id === 'bowler') {
            this.bowlerArmGroup = rightArmGroup;
            leftArmGroup.rotation.set(-0.25, 0, -0.15);
            rightArmGroup.rotation.set(-0.25, 0, 0.15);
        } else if (isKeeper) {
            // Wicket keeper crouch stance + gloves
            bodyGroup.position.y = -0.22;
            torso.rotation.x = 0.28;
            leftArmGroup.rotation.set(-0.85, 0, -0.2);
            rightArmGroup.rotation.set(-0.85, 0, 0.2);
            const gloveMat = new THREE.MeshStandardMaterial({ color: 0xf8fafc, roughness: 0.4 });
            const lGlove = new THREE.Mesh(new THREE.BoxGeometry(0.14, 0.18, 0.14), gloveMat);
            lGlove.position.set(0, -0.55, 0.04);
            leftArmGroup.add(lGlove);
            const rGlove = new THREE.Mesh(new THREE.BoxGeometry(0.14, 0.18, 0.14), gloveMat);
            rGlove.position.set(0, -0.55, 0.04);
            rightArmGroup.add(rGlove);
        } else {
            // Athletic fielder stance
            leftArmGroup.rotation.set(-0.35, 0, -0.18);
            rightArmGroup.rotation.set(-0.35, 0, 0.18);
        }

        // Position and orient toward action
        group.position.set(x, 0, z);
        if (id === 'striker') {
            group.rotation.y = Math.PI; // Face bowler (-Z)
        } else if (id === 'nonStriker' || id === 'bowler') {
            group.rotation.y = 0; // Face striker (+Z)
        } else {
            // Fielders look toward striker crease (0, 0, 10)
            group.lookAt(0, 0, 10);
        }

        this.fieldGroup.add(group);
        this.players[id] = group;
        this.playerMeta[id] = {
            id,
            name: labelName,
            role,
            shortCode: shortCode || role.toUpperCase(),
            statText: '',
            bodyGroup,
            leftLeg,
            rightLeg,
            leftArmGroup,
            rightArmGroup,
            halo,
            isRunning: false,
            runSpeed: 16,
            defaultArmRot: id === 'striker'
                ? { lx: -0.6, lz: -0.35, rx: -0.55, rz: 0.3 }
                : (id === 'nonStriker'
                    ? { lx: -0.15, lz: -0.1, rx: -0.35, rz: 0.15 }
                    : (isKeeper
                        ? { lx: -0.85, lz: -0.2, rx: -0.85, rz: 0.2 }
                        : (isBowler
                            ? { lx: -0.25, lz: -0.15, rx: -0.25, rz: 0.15 }
                            : { lx: -0.35, lz: -0.18, rx: -0.35, rz: 0.18 }))),
            phase: Math.random() * Math.PI * 2
        };

        // Rich Broadcast Floating Nameplate
        const label = document.createElement('div');
        label.className = `field3d-player-pill role-${role}`;
        const borderCol = isBatting ? '#ffb703' : (isKeeper ? '#15d17a' : '#00d4ff');
        const badgeBg = isBatting ? '#ffb703' : (isKeeper ? '#15d17a' : '#00d4ff');
        const badgeText = isBatting ? '#07111a' : '#041219';

        label.style.position = 'absolute';
        label.style.transform = 'translate(-50%, -100%)';
        label.style.display = 'inline-flex';
        label.style.alignItems = 'center';
        label.style.gap = '5px';
        label.style.padding = this.options.isMini ? '2px 7px' : '3px 9px';
        label.style.borderRadius = '999px';
        label.style.background = 'rgba(7, 15, 22, 0.84)';
        label.style.border = `1px solid ${borderCol}`;
        label.style.color = '#f8fafc';
        label.style.fontSize = this.options.isMini ? '9px' : '11px';
        label.style.fontWeight = '700';
        label.style.fontFamily = "'Outfit', system-ui, sans-serif";
        label.style.whiteSpace = 'nowrap';
        label.style.boxShadow = `0 4px 14px rgba(0,0,0,0.55), 0 0 10px ${borderCol}33`;
        label.dataset.baseShadow = label.style.boxShadow;
        label.style.backdropFilter = 'blur(6px)';
        label.style.transition = 'opacity 0.2s, transform 0.2s';
        label.style.cursor = this.options.isMini ? 'default' : 'pointer';
        label.style.pointerEvents = this.options.isMini ? 'none' : 'auto';

        const tagSpan = document.createElement('span');
        tagSpan.className = 'pill-tag';
        tagSpan.style.background = badgeBg;
        tagSpan.style.color = badgeText;
        tagSpan.style.padding = '1px 5px';
        tagSpan.style.borderRadius = '999px';
        tagSpan.style.fontSize = this.options.isMini ? '8px' : '9px';
        tagSpan.style.fontWeight = '800';
        tagSpan.textContent = shortCode || role.toUpperCase();

        const nameSpan = document.createElement('span');
        nameSpan.className = 'pill-name';
        nameSpan.textContent = labelName;

        const statSpan = document.createElement('span');
        statSpan.className = 'pill-stat';
        statSpan.style.color = borderCol;
        statSpan.style.fontWeight = '800';
        statSpan.style.display = 'none';

        label.appendChild(tagSpan);
        label.appendChild(nameSpan);
        label.appendChild(statSpan);

        if (!this.options.isMini) {
            label.addEventListener('click', (e) => {
                e.stopPropagation();
                this.selectPlayer(id);
            });
        }

        this.labelOverlay.appendChild(label);
        this.playerLabels[id] = {
            element: label,
            tagSpan,
            nameSpan,
            statSpan,
            group
        };
        this.updateLabelDensity(this.container.clientWidth || 640);
    }

    selectPlayer(id) {
        this.selectedPlayerId = id;
        Object.keys(this.playerLabels).forEach(pid => {
            const el = this.playerLabels[pid].element;
            el.style.boxShadow = pid === id
                ? '0 0 0 2px #ffffff, 0 8px 24px rgba(21,209,122,0.55)'
                : el.dataset.baseShadow || '0 4px 14px rgba(0,0,0,0.55)';
        });

        if (typeof this.options.onPlayerSelect === 'function') {
            this.options.onPlayerSelect(id, this.playerMeta[id], this.latestMatchData);
        }
    }

    focusPlayer(id) {
        const player = this.players[id];
        if (!player || !this.camera) return;
        this.selectPlayer(id);

        const worldPos = new THREE.Vector3();
        player.getWorldPosition(worldPos);
        const offset = new THREE.Vector3(6, 4.5, worldPos.z > 0 ? 8 : -8);
        const targetPos = worldPos.clone().add(offset);

        if (this.controls) this.controls.enabled = false;
        this.currentCameraView = 'free';

        gsap.to(this.camera.position, {
            x: targetPos.x,
            y: targetPos.y,
            z: targetPos.z,
            duration: 1.2,
            ease: 'power2.inOut',
            onUpdate: () => {
                this.camera.lookAt(worldPos.x, worldPos.y + 1.2, worldPos.z);
            },
            onComplete: () => {
                if (this.controls) {
                    this.controls.target.set(worldPos.x, worldPos.y + 1.2, worldPos.z);
                    this.controls.enabled = true;
                }
            }
        });
    }

    setLabelsVisible(visible) {
        this.labelsVisible = !!visible;
        if (this.labelOverlay) {
            this.labelOverlay.style.display = this.labelsVisible ? 'block' : 'none';
        }
    }

    updateState(data) {
        if (!data) return;
        this.latestMatchData = data;
        this.activeInnings = data.innings;

        // 1. Update Stadium Jumbotron 3D Screen
        this.renderJumbotronTexture(data);

        // 2. Sync Striker, Non-Striker & Bowler Names + Live Stats in Ground
        if (data.next_striker && data.next_striker.name) {
            const r = data.next_striker.runs ?? 0;
            const b = data.next_striker.balls ?? 0;
            this.updatePlayerLabel('striker', data.next_striker.name, `${r}*(${b})`, '★');
        }
        if (data.non_striker && data.non_striker.name) {
            const r = data.non_striker.runs ?? 0;
            const b = data.non_striker.balls ?? 0;
            this.updatePlayerLabel('nonStriker', data.non_striker.name, `${r}(${b})`, 'NS');
        }
        if (data.bowler && data.bowler.name) {
            const ov = data.bowler.overs || '0.0';
            const wk = data.bowler.wickets ?? 0;
            this.updatePlayerLabel('bowler', data.bowler.name, `${wk}W (${ov})`, '⚡');
        }

        // 3. Sync Fielder setup preset positions
        if (data.field_setup && data.field_setup !== this.fieldSetup) {
            this.animateFieldSetupTransition(data.field_setup);
        }

        // 4. Over Completion Rotation
        if (data.score && data.score.overs) {
            const currentOver = Math.floor(parseFloat(data.score.overs));
            if (this.currentOverNum !== null && currentOver !== this.currentOverNum) {
                const targetRotation = (currentOver % 2) * Math.PI;
                gsap.to(this.fieldGroup.rotation, {
                    y: targetRotation,
                    duration: 2.0,
                    ease: 'power2.inOut'
                });
            }
            this.currentOverNum = currentOver;
        }

        // 5. Trigger Bowling/Shot/Wicket Animation on new Ball ID
        if (data.last_ball_details && data.last_ball_details.id !== this.lastBallId) {
            const isFirstLoad = (this.lastBallId === null);
            this.lastBallId = data.last_ball_details.id;

            if (!isFirstLoad) {
                this.triggerLiveBallSequence(data.last_ball_details);
            }
        }
    }

    updatePlayerLabel(id, name, statText = '', shortTag = null) {
        const labelObj = this.playerLabels[id];
        if (!labelObj) return;

        labelObj.nameSpan.textContent = name;
        if (shortTag) {
            labelObj.tagSpan.textContent = shortTag;
        }
        if (statText) {
            labelObj.statSpan.textContent = statText;
            labelObj.statSpan.style.display = 'inline';
        } else {
            labelObj.statSpan.style.display = 'none';
        }

        if (this.playerMeta[id]) {
            this.playerMeta[id].name = name;
            this.playerMeta[id].statText = statText;
        }
    }

    animateFieldSetupTransition(newPreset) {
        if (!this.fieldPresets[newPreset]) return;
        this.fieldSetup = newPreset;
        const preset = this.fieldPresets[newPreset];

        Object.keys(preset).forEach(key => {
            const targetPos = preset[key];
            const playerGroup = this.players[key];
            if (playerGroup) {
                gsap.to(playerGroup.position, {
                    x: targetPos.x,
                    z: targetPos.z,
                    duration: 1.4,
                    ease: 'power2.out',
                    onUpdate: () => {
                        if (key !== 'bowler' && key !== 'keeper') {
                            playerGroup.lookAt(0, 0, 10);
                        }
                    }
                });
                if (key !== 'bowler') {
                    this.updatePlayerLabel(key, targetPos.name, '', targetPos.short);
                }
            }
        });
    }

    setCameraView(view, instant = false) {
        if (!this.camera) return;
        this.currentCameraView = view;

        if (view === 'drone' || view === 'follow') {
            if (this.controls) this.controls.enabled = false;
            if (view === 'follow') {
                this._followLook.set(0, 1.2, 6);
            }
            return;
        }

        let targetPos, targetLookAt;
        switch (view) {
            case 'broadcast':
                targetPos = { x: 42, y: 31, z: -56 };
                targetLookAt = { x: 0, y: 2.5, z: 0 };
                break;
            case 'bowler':
                targetPos = { x: 0, y: 5.5, z: -24 };
                targetLookAt = { x: 0, y: 1.2, z: 12 };
                break;
            case 'batsman':
                targetPos = { x: 0, y: 4.8, z: 21 };
                targetLookAt = { x: 0, y: 1.4, z: -12 };
                break;
            case 'top':
                targetPos = { x: 0.1, y: 96, z: 0.1 };
                targetLookAt = { x: 0, y: 0, z: 0 };
                break;
            case 'free':
            default:
                if (this.controls) {
                    this.controls.enabled = true;
                }
                return;
        }

        if (instant) {
            this.camera.position.set(targetPos.x, targetPos.y, targetPos.z);
            this.camera.lookAt(targetLookAt.x, targetLookAt.y, targetLookAt.z);
            if (this.controls) {
                this.controls.target.set(targetLookAt.x, targetLookAt.y, targetLookAt.z);
                this.controls.update();
            }
            return;
        }

        if (this.controls) {
            this.controls.enabled = false;
        }

        gsap.to(this.camera.position, {
            x: targetPos.x,
            y: targetPos.y,
            z: targetPos.z,
            duration: 1.35,
            ease: 'power2.inOut',
            onUpdate: () => {
                this.camera.lookAt(targetLookAt.x, targetLookAt.y, targetLookAt.z);
            },
            onComplete: () => {
                if (this.controls) {
                    this.controls.target.set(targetLookAt.x, targetLookAt.y, targetLookAt.z);
                    this.controls.enabled = this.options.isInteractive;
                }
            }
        });
    }

    setPlayerRunning(id, running, speed = 16) {
        const meta = this.playerMeta[id];
        if (!meta) return;
        meta.isRunning = !!running;
        meta.runSpeed = speed;
        if (!running) {
            if (meta.leftLeg) meta.leftLeg.rotation.x = 0;
            if (meta.rightLeg) meta.rightLeg.rotation.x = 0;
            if (meta.bodyGroup) meta.bodyGroup.rotation.x = 0;
            if (meta.leftArmGroup && meta.defaultArmRot) {
                meta.leftArmGroup.rotation.set(meta.defaultArmRot.lx, 0, meta.defaultArmRot.lz);
            }
            if (meta.rightArmGroup && meta.defaultArmRot) {
                meta.rightArmGroup.rotation.set(meta.defaultArmRot.rx, 0, meta.defaultArmRot.rz);
            }
        }
    }

    resetActionActors() {
        if (this.activeBallTimeline) {
            this.activeBallTimeline.kill();
            this.activeBallTimeline = null;
        }
        if (this.activeOverlayEls && this.activeOverlayEls.length) {
            this.activeOverlayEls.forEach(el => {
                if (el && el.parentNode) {
                    gsap.killTweensOf(el);
                    el.remove();
                }
            });
            this.activeOverlayEls = [];
        }

        const preset = this.fieldPresets[this.fieldSetup] || this.fieldPresets.normal;
        Object.keys(this.players).forEach(id => {
            const p = this.players[id];
            if (!p) return;
            gsap.killTweensOf(p.position);
            gsap.killTweensOf(p.rotation);
            this.setPlayerRunning(id, false);

            if (id === 'striker') {
                p.position.set(0, 0, 9.2);
                p.rotation.set(0, Math.PI, 0);
            } else if (id === 'nonStriker') {
                p.position.set(-1.1, 0, -9.2);
                p.rotation.set(0, 0, 0);
            } else if (id === 'bowler') {
                p.position.set(0, 0, -19.5);
                p.rotation.set(0, 0, 0);
            } else if (preset[id]) {
                p.position.set(preset[id].x, 0, preset[id].z);
                if (id === 'keeper') {
                    p.rotation.set(0, 0, 0);
                    p.lookAt(0, 0, 9.2);
                } else {
                    p.lookAt(0, 0, 10);
                }
            }
        });

        if (this.ball) {
            gsap.killTweensOf(this.ball.position);
            gsap.killTweensOf(this.ball.scale);
            this.ball.scale.set(1, 1, 1);
            this.ball.position.set(0, -5, 0);
        }
        if (this.batMesh) {
            gsap.killTweensOf(this.batMesh.rotation);
            this.batMesh.rotation.set(0.35, -0.2, -0.35);
        }
        if (this.bowlerArmGroup) {
            gsap.killTweensOf(this.bowlerArmGroup.rotation);
            this.bowlerArmGroup.rotation.set(-0.25, 0, 0.15);
        }
        this.resetWickets();
    }

    spawn3DScoreSprite(text, accentHex = '#15d17a', x = 0, y = 2.8, z = 6) {
        if (!this.fieldGroup) return;
        const canvas = document.createElement('canvas');
        canvas.width = 512;
        canvas.height = 256;
        const ctx = canvas.getContext('2d');

        ctx.clearRect(0, 0, 512, 256);
        ctx.fillStyle = 'rgba(7, 15, 22, 0.88)';
        ctx.strokeStyle = accentHex;
        ctx.lineWidth = 8;
        ctx.beginPath();
        if (ctx.roundRect) {
            ctx.roundRect(36, 44, 440, 168, 44);
        } else {
            ctx.rect(36, 44, 440, 168);
        }
        ctx.fill();
        ctx.stroke();

        ctx.fillStyle = accentHex;
        ctx.font = '900 92px Outfit, Arial, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(text, 256, 130);

        const tex = new THREE.CanvasTexture(canvas);
        const mat = new THREE.SpriteMaterial({ map: tex, transparent: true, opacity: 0, depthTest: false });
        const sprite = new THREE.Sprite(mat);
        sprite.position.set(x, y, z);
        sprite.scale.set(4.5, 2.25, 1);
        this.fieldGroup.add(sprite);

        gsap.to(mat, { opacity: 1, duration: 0.2, ease: 'power2.out' });
        gsap.to(sprite.scale, { x: 6.2, y: 3.1, duration: 0.45, ease: 'back.out(1.7)' });
        gsap.to(sprite.position, { y: y + 3.2, duration: 1.5, ease: 'power1.out' });
        gsap.to(mat, {
            opacity: 0,
            duration: 0.45,
            delay: 1.1,
            onComplete: () => {
                this.fieldGroup.remove(sprite);
                tex.dispose();
                mat.dispose();
            }
        });
    }

    spawnCreasePulse(zPos, colorHex = 0x15d17a) {
        if (!this.fieldGroup) return;
        const ringGeom = new THREE.RingGeometry(0.45, 0.72, 32);
        ringGeom.rotateX(-Math.PI / 2);
        const ringMat = new THREE.MeshBasicMaterial({
            color: colorHex,
            side: THREE.DoubleSide,
            transparent: true,
            opacity: 0.95
        });
        const ring = new THREE.Mesh(ringGeom, ringMat);
        ring.position.set(0, 0.04, zPos);
        this.fieldGroup.add(ring);

        gsap.to(ring.scale, { x: 3.2, y: 3.2, z: 3.2, duration: 0.55, ease: 'power2.out' });
        gsap.to(ringMat, {
            opacity: 0,
            duration: 0.55,
            onComplete: () => {
                this.fieldGroup.remove(ring);
                ringGeom.dispose();
                ringMat.dispose();
            }
        });
    }

    showPitchRunTracker(totalRuns, extraType = 'none') {
        if (this.options.isMini || !this.container) return null;
        const tracker = document.createElement('div');
        tracker.style.position = 'absolute';
        tracker.style.top = '18%';
        tracker.style.left = '50%';
        tracker.style.zIndex = '24';
        tracker.style.pointerEvents = 'none';
        tracker.style.padding = '9px 20px';
        tracker.style.borderRadius = '999px';
        tracker.style.background = 'rgba(7, 15, 22, 0.88)';
        tracker.style.border = '1.5px solid #00d4ff';
        tracker.style.boxShadow = '0 0 28px rgba(0, 212, 255, 0.35)';
        tracker.style.backdropFilter = 'blur(10px)';
        tracker.style.display = 'flex';
        tracker.style.alignItems = 'center';
        tracker.style.gap = '10px';
        tracker.style.fontFamily = "'Outfit', sans-serif";

        const prefix = extraType === 'no_ball' ? 'NB + ' : '';
        const dotsHtml = Array.from({ length: totalRuns }, (_, idx) =>
            `<span data-step="${idx + 1}" style="width:22px;height:22px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:900;background:rgba(255,255,255,0.12);color:#94a3b8;border:1px solid rgba(255,255,255,0.2);transition:all 0.2s;">${idx + 1}</span>`
        ).join('');

        tracker.innerHTML = `
            <span style="font-size:0.78rem;font-weight:800;letter-spacing:0.08em;color:#00d4ff;">🏃 PITCH RUN</span>
            <span class="run-label" style="font-size:0.95rem;font-weight:900;color:#ffffff;">${prefix}RUNNING...</span>
            <span style="display:inline-flex;gap:5px;">${dotsHtml}</span>
        `;

        this.container.appendChild(tracker);
        this.activeOverlayEls.push(tracker);
        gsap.fromTo(
            tracker,
            { opacity: 0, y: -12, xPercent: -50 },
            { opacity: 1, y: 0, xPercent: -50, duration: 0.28, ease: 'power2.out' }
        );

        return {
            markRun: (completed) => {
                const stepEl = tracker.querySelector(`[data-step="${completed}"]`);
                if (stepEl) {
                    stepEl.style.background = '#15d17a';
                    stepEl.style.color = '#04140c';
                    stepEl.style.borderColor = '#15d17a';
                    stepEl.style.transform = 'scale(1.18)';
                }
                const labelEl = tracker.querySelector('.run-label');
                if (labelEl) {
                    const txt = completed === 1 ? '1 RUN' : `${completed} RUNS`;
                    labelEl.textContent = `${prefix}${txt}`;
                    labelEl.style.color = '#15d17a';
                }
            },
            finish: () => {
                gsap.to(tracker, {
                    opacity: 0,
                    y: -10,
                    duration: 0.35,
                    delay: 0.9,
                    onComplete: () => tracker.remove()
                });
            }
        };
    }

    setSlowMotion(enabled) {
        this.slowMoEnabled = !!enabled;
        if (this.activeBallTimeline) {
            this.activeBallTimeline.timeScale(this.slowMoEnabled ? 0.35 : 1);
        }
    }

    setAnalyticsOverlays(balls) {
        if (!Array.isArray(balls)) return;
        this.recentAnalyticsBalls = balls.slice(-36);
        if (this.wagon3dVisible) this.rebuildWagon3D();
        if (this.pitchMap3dVisible) this.rebuildPitchMap3D();
    }

    setWagon3DVisible(visible) {
        this.wagon3dVisible = !!visible;
        if (this.wagon3dVisible) {
            this.rebuildWagon3D();
        } else if (this.wagon3dGroup) {
            this.wagon3dGroup.visible = false;
        }
    }

    setPitchMap3DVisible(visible) {
        this.pitchMap3dVisible = !!visible;
        if (this.pitchMap3dVisible) {
            this.rebuildPitchMap3D();
        } else if (this.pitchMap3dGroup) {
            this.pitchMap3dGroup.visible = false;
        }
    }

    _disposeGroup(group) {
        if (!group) return;
        while (group.children.length > 0) {
            const child = group.children.pop();
            if (child.geometry) child.geometry.dispose();
            if (child.material) {
                if (Array.isArray(child.material)) child.material.forEach(m => m.dispose());
                else child.material.dispose();
            }
        }
    }

    rebuildWagon3D() {
        if (!this.fieldGroup) return;
        if (!this.wagon3dGroup) {
            this.wagon3dGroup = new THREE.Group();
            this.fieldGroup.add(this.wagon3dGroup);
        }
        this._disposeGroup(this.wagon3dGroup);
        this.wagon3dGroup.visible = true;

        // Ground distance calibration rings (30y / 50m / boundary)
        [30, 44].forEach((r, idx) => {
            const ringGeom = new THREE.RingGeometry(r - 0.14, r + 0.14, 64);
            ringGeom.rotateX(-Math.PI / 2);
            const ringMat = new THREE.MeshBasicMaterial({
                color: idx === 0 ? 0x38bdf8 : 0x15d17a,
                side: THREE.DoubleSide,
                transparent: true,
                opacity: 0.24
            });
            const ring = new THREE.Mesh(ringGeom, ringMat);
            ring.position.y = 0.04;
            this.wagon3dGroup.add(ring);
        });

        const src = this.recentAnalyticsBalls.length ? this.recentAnalyticsBalls : (this.latestMatchData?.last_six_balls || []);
        src.forEach((b, idx) => {
            const runs = Number(b.runs_off_bat ?? b.runs ?? 0);
            const isWkt = !!b.is_wicket;
            if (!isWkt && runs <= 0) return;

            let angle;
            let dist;
            if (b.shot_angle !== null && b.shot_angle !== undefined && b.shot_angle !== '' &&
                b.shot_distance !== null && b.shot_distance !== undefined && b.shot_distance !== '') {
                angle = ((Number(b.shot_angle) - 90) * Math.PI) / 180;
                const pct = Math.min(100, Math.max(14, Number(b.shot_distance)));
                dist = (pct / 100) * (runs >= 6 ? 68 : 54);
            } else {
                // Spread deterministically across field when coords aren't stored yet
                angle = ((idx * 137.5) % 360) * Math.PI / 180;
                dist = runs >= 6 ? 66 : (runs === 4 ? 54 : (runs === 3 ? 42 : (runs === 2 ? 28 : 18)));
            }

            const ex = Math.cos(angle) * dist;
            const ez = Math.sin(angle) * dist;
            const color = isWkt ? 0xef4444 : (runs >= 6 ? 0xec4899 : (runs === 4 ? 0xfacc15 : 0x38bdf8));
            const apex = runs >= 6 ? 21 : (runs === 4 ? 3.4 : 2.6);

            const curve = new THREE.QuadraticBezierCurve3(
                new THREE.Vector3(0, 0.75, 9.2),
                new THREE.Vector3(ex * 0.5, apex, 9.2 + (ez - 9.2) * 0.5),
                new THREE.Vector3(ex, runs >= 6 ? 4.5 : 0.25, ez)
            );
            const tubeGeom = new THREE.TubeGeometry(curve, 28, runs >= 6 ? 0.16 : 0.1, 6, false);
            const tubeMat = new THREE.MeshBasicMaterial({
                color,
                transparent: true,
                opacity: 0.58,
                blending: THREE.AdditiveBlending,
                depthWrite: false
            });
            this.wagon3dGroup.add(new THREE.Mesh(tubeGeom, tubeMat));

            // Glowing landing node on turf
            const dot = new THREE.Mesh(
                new THREE.SphereGeometry(runs >= 4 ? 0.55 : 0.34, 10, 10),
                new THREE.MeshBasicMaterial({ color, transparent: true, opacity: 0.9 })
            );
            dot.position.set(ex, runs >= 6 ? 4.5 : 0.35, ez);
            this.wagon3dGroup.add(dot);
        });
    }

    rebuildPitchMap3D() {
        if (!this.fieldGroup) return;
        if (!this.pitchMap3dGroup) {
            this.pitchMap3dGroup = new THREE.Group();
            this.fieldGroup.add(this.pitchMap3dGroup);
        }
        this._disposeGroup(this.pitchMap3dGroup);
        this.pitchMap3dGroup.visible = true;

        // Subtle pitch length zone bands (Yorker, Full, Good, Short)
        const zones = [
            { z: 7.4, len: 2.8, color: 0x15d17a },
            { z: 4.1, len: 3.6, color: 0x38bdf8 },
            { z: 0.0, len: 4.4, color: 0xfacc15 },
            { z: -4.4, len: 4.2, color: 0xf97316 }
        ];
        zones.forEach(zone => {
            const zGeom = new THREE.PlaneGeometry(3.0, zone.len);
            zGeom.rotateX(-Math.PI / 2);
            const zMat = new THREE.MeshBasicMaterial({
                color: zone.color,
                transparent: true,
                opacity: 0.14,
                depthWrite: false
            });
            const m = new THREE.Mesh(zGeom, zMat);
            m.position.set(0, 0.045, zone.z);
            this.pitchMap3dGroup.add(m);
        });

        const src = this.recentAnalyticsBalls.length ? this.recentAnalyticsBalls : (this.latestMatchData?.last_six_balls || []);
        src.forEach((b, idx) => {
            const runs = Number(b.runs_off_bat ?? b.runs ?? 0);
            const isWkt = !!b.is_wicket;
            let bx = 0;
            let bz = 2.4;
            if (b.pitch_x !== null && b.pitch_x !== undefined && b.pitch_x !== '' &&
                b.pitch_y !== null && b.pitch_y !== undefined && b.pitch_y !== '') {
                const px = Math.min(100, Math.max(0, Number(b.pitch_x)));
                const py = Math.min(100, Math.max(0, Number(b.pitch_y)));
                bx = ((px - 50) / 50) * 1.3;
                bz = -6.5 + (py / 100) * 15.0;
            } else {
                bx = Math.sin(idx * 2.1) * 0.9;
                bz = -3.5 + ((idx * 1.9) % 11.5);
            }
            const color = isWkt ? 0xef4444 : (runs >= 6 ? 0xec4899 : (runs === 4 ? 0xfacc15 : (runs > 0 ? 0x38bdf8 : 0x94a3b8)));
            const marker = new THREE.Mesh(
                new THREE.CylinderGeometry(isWkt ? 0.24 : 0.18, isWkt ? 0.24 : 0.18, 0.07, 16),
                new THREE.MeshBasicMaterial({ color, transparent: true, opacity: 0.92 })
            );
            marker.position.set(bx, 0.08, bz);
            this.pitchMap3dGroup.add(marker);

            if (isWkt || runs >= 4) {
                const ringGeom = new THREE.RingGeometry(0.24, 0.34, 20);
                ringGeom.rotateX(-Math.PI / 2);
                const ring = new THREE.Mesh(
                    ringGeom,
                    new THREE.MeshBasicMaterial({ color, side: THREE.DoubleSide, transparent: true, opacity: 0.72 })
                );
                ring.position.set(bx, 0.09, bz);
                this.pitchMap3dGroup.add(ring);
            }
        });
    }

    triggerLiveBallSequence(ballDetails, options = {}) {
        if (!ballDetails) return;
        this.resetActionActors();
        this.isAnimating = true;

        const bowler = this.players['bowler'];
        const striker = this.players['striker'];
        const nonStriker = this.players['nonStriker'];
        const keeper = this.players['keeper'];
        if (!bowler || !striker) {
            this.isAnimating = false;
            return;
        }

        const runs = Number(ballDetails.runs || 0);
        const extraType = ballDetails.extra_type || 'none';
        const isWicket = !!ballDetails.is_wicket;
        const totalBallRuns = Number(ballDetails.total_runs ?? (runs + (extraType === 'wide' || extraType === 'no_ball' ? 1 : 0)));

        const originalBowlerPos = { x: 0, z: -11.5 };
        const tl = gsap.timeline({
            onComplete: () => {
                this.setPlayerRunning('bowler', false);
                this.isAnimating = false;
                if (this.ballLight) this.ballLight.visible = false;
                this.activeBallTimeline = null;
            }
        });
        if (this.ballLight) this.ballLight.visible = true;
        const useSlowMo = options.slowMo !== undefined ? !!options.slowMo : this.slowMoEnabled;
        tl.timeScale(useSlowMo ? 0.35 : 1);
        this.activeBallTimeline = tl;

        // 1. Bowler Run-Up with snappy animated stride
        this.setPlayerRunning('bowler', true, 19);
        tl.to(bowler.position, {
            z: -10.5,
            duration: 0.48,
            ease: 'power1.in',
            onComplete: () => {
                this.setPlayerRunning('bowler', false);
                if (extraType === 'no_ball') {
                    this.spawnCreasePulse(-9.0, 0xef4444);
                }
            }
        });

        // 2. Bowling arm windmill + Hawk-Eye delivery speed readout
        if (this.bowlerArmGroup) {
            tl.to(this.bowlerArmGroup.rotation, {
                x: -Math.PI * 2,
                duration: 0.3,
                ease: 'power1.in',
                onStart: () => {
                    this.ball.position.set(0.35, 1.9, -10.2);
                    if (!this.options.isMini) this.spawnSpeedReadout();
                }
            });
            tl.set(this.bowlerArmGroup.rotation, { x: -0.25 });
        }

        let bounceZ = 2.4;
        let bounceX = 0;
        let finalX = 0;
        let finalY = 0.25;
        let finalZ = 10.5;
        let deliveryDuration = 0.52;

        if (extraType === 'wide') {
            bounceX = 1.45;
            finalX = 3.1;
            finalZ = 14.5;
            finalY = 0.95;
            deliveryDuration = 0.55;
        } else if (isWicket && ballDetails.wicket_type === 'bowled') {
            bounceZ = 4.2;
            finalX = 0.05;
            finalZ = 10.2;
            finalY = 0.65;
            deliveryDuration = 0.45;
        } else if (runs === 0 && !isWicket) {
            bounceZ = 2.0;
            finalX = 0.2;
            finalZ = 14.0;
            finalY = 0.95;
        } else {
            // Use real tapped pitch coordinates when available (0..100 mapped onto pitch strip)
            if (ballDetails.pitch_x !== null && ballDetails.pitch_x !== undefined && ballDetails.pitch_x !== '' &&
                ballDetails.pitch_y !== null && ballDetails.pitch_y !== undefined && ballDetails.pitch_y !== '') {
                const px = Math.min(100, Math.max(0, Number(ballDetails.pitch_x)));
                const py = Math.min(100, Math.max(0, Number(ballDetails.pitch_y)));
                bounceX = ((px - 50) / 50) * 1.35;
                bounceZ = -8 + (py / 100) * 16.5;
            } else {
                bounceZ = 2.2;
            }

            // Use real tapped Wagon Wheel shot angle/distance when available
            let angle;
            let distance;
            if (ballDetails.shot_angle !== null && ballDetails.shot_angle !== undefined && ballDetails.shot_angle !== '' &&
                ballDetails.shot_distance !== null && ballDetails.shot_distance !== undefined && ballDetails.shot_distance !== '') {
                angle = ((Number(ballDetails.shot_angle) - 90) * Math.PI) / 180;
                const pct = Math.min(100, Math.max(12, Number(ballDetails.shot_distance)));
                distance = (pct / 100) * (runs >= 6 ? 78 : 60);
            } else {
                angle = this.getShotAngleForRuns(runs);
                distance = runs >= 6 ? 76 : (runs === 4 ? 56 : (runs >= 5 ? 48 : (runs === 3 ? 43 : (runs === 2 ? 28 : 17))));
            }
            finalX = Math.cos(angle) * distance;
            finalZ = Math.sin(angle) * distance;
            if (runs >= 6) {
                finalY = 7.5;
            } else if (runs === 4) {
                finalY = 0.35;
            } else {
                finalY = 0.22;
            }
        }

        // 3. Delivery to pitch bounce
        tl.to(this.ball.position, {
            x: bounceX,
            y: 0.14,
            z: bounceZ,
            duration: deliveryDuration * 0.62,
            ease: 'power1.in',
            onComplete: () => {
                this.spawnBounceRipple(bounceX, bounceZ, extraType === 'wide' ? 0xf59e0b : 0x00d4ff);
            }
        });

        // 4. Ball reaches striker / wide / stumps
        const contactX = extraType === 'wide' ? 2.1 : (isWicket ? 0.05 : 0);
        const contactY = extraType === 'wide' ? 0.72 : (isWicket ? 0.65 : 0.85);
        const contactZ = extraType === 'wide' ? 10.5 : (isWicket ? 10.1 : 9.2);

        const postShotCurve = new THREE.QuadraticBezierCurve3(
            new THREE.Vector3(contactX, contactY, contactZ),
            new THREE.Vector3(
                finalX * 0.5,
                runs >= 6 ? 26 : (runs === 4 ? 2.6 : 3.2),
                contactZ + (finalZ - contactZ) * 0.5
            ),
            new THREE.Vector3(finalX, finalY, finalZ)
        );

        tl.to(this.ball.position, {
            x: contactX,
            y: contactY,
            z: contactZ,
            duration: deliveryDuration * 0.38,
            ease: 'none',
            onComplete: () => {
                if (this.batMesh && !isWicket && extraType !== 'wide') {
                    const bigSwing = runs >= 4;
                    gsap.to(this.batMesh.rotation, {
                        x: bigSwing ? -0.95 : -0.55,
                        y: bigSwing ? -1.05 : -0.7,
                        z: bigSwing ? 1.15 : 0.85,
                        duration: 0.15,
                        ease: 'power2.out'
                    });
                    gsap.to(this.batMesh.rotation, {
                        x: 0.35,
                        y: -0.2,
                        z: -0.35,
                        duration: 0.4,
                        delay: 0.55,
                        ease: 'power1.inOut'
                    });
                }

                // Wide ball keeper sidestep
                if (extraType === 'wide' && keeper) {
                    gsap.to(keeper.position, { x: 2.6, duration: 0.28, ease: 'power2.out' });
                }

                // Draw glowing trajectory for scoring shots or wickets
                if (runs > 0 || isWicket) {
                    this.drawTrajectoryLine(postShotCurve, runs, isWicket);
                }

                // Start batsmen pitch running immediately on bat contact for 1, 2, 3, 5 runs!
                if (!isWicket && extraType !== 'wide' && runs >= 1 && runs !== 4 && runs < 6) {
                    this.triggerBatsmenRuns(runs, extraType, totalBallRuns);
                }
            }
        });

        // 5. Shot travel (Parabolic 3D curve for SIX+, bouncing skim for FOUR, arc+roll for 1-3, keeper collect for dot/wide)
        if (runs >= 6 && !isWicket && extraType !== 'wide') {
            const arcProgress = { t: 0 };
            tl.to(arcProgress, {
                t: 1,
                duration: 1.35,
                ease: 'power1.out',
                onUpdate: () => {
                    const pt = postShotCurve.getPoint(arcProgress.t);
                    this.ball.position.copy(pt);
                },
                onComplete: () => {
                    const shotDistM = Math.max(66, Math.round(Math.hypot(finalX, finalZ - 9.2) * 1.18));
                    const headline = extraType === 'no_ball'
                        ? `NO BALL + SIX! (+${totalBallRuns})`
                        : (runs > 6 ? `${runs} RUNS!` : `SIX! ${shotDistM}m`);
                    const subline = extraType === 'no_ball'
                        ? `FREE HIT NEXT BALL • +${totalBallRuns} RUNS • ${shotDistM}m`
                        : `MAXIMUM 6 RUNS • ${shotDistM}m INTO THE STANDS`;

                    this.triggerBanner(headline, '#ec4899', subline);
                    this.triggerLedAlert('#ec4899', `MAXIMUM SIX!  •  ${shotDistM}m  •  +${totalBallRuns} RUNS  •  `);
                    this.spawn3DScoreSprite(`+${totalBallRuns} (${shotDistM}m)`, '#ec4899', 0, 3.2, 8);
                    this.triggerCelebrationFX(finalX * 0.85, 8, finalZ * 0.85, 0xec4899);
                    this.triggerCelebrationFX(0, 18, -58, 0xffb703);
                    this.addWagonLine(finalX * 0.85, finalZ * 0.85, 0xec4899);
                    this.signalUmpire('six');
                    this.triggerCameraShake(0.45, 0.35);

                    // Batsman celebratory bat raise
                    const sMeta = this.playerMeta['striker'];
                    if (sMeta && sMeta.rightArmGroup && this.batMesh) {
                        gsap.to(sMeta.rightArmGroup.rotation, { x: -2.4, duration: 0.3, yoyo: true, repeat: 1 });
                    }
                    this.ball.position.set(0, -5, 0);
                }
            });
        } else if (runs === 4 && !isWicket && extraType !== 'wide') {
            // Fast 2-stage boundary drive with turf bounce
            const midBounceX = finalX * 0.42;
            const midBounceZ = contactZ + (finalZ - contactZ) * 0.42;
            const fielderTrigger = { fired: false };

            tl.to(this.ball.position, {
                x: midBounceX,
                y: 0.14,
                z: midBounceZ,
                duration: 0.38,
                ease: 'power1.in',
                onStart: () => {
                    this.triggerFielderChase(finalX, finalZ, runs);
                    fielderTrigger.fired = true;
                },
                onComplete: () => {
                    this.spawnBounceRipple(midBounceX, midBounceZ, 0xffb703);
                }
            });

            tl.to(this.ball.position, {
                x: finalX,
                y: 0.25,
                z: finalZ,
                duration: 0.55,
                ease: 'power1.out',
                onComplete: () => {
                    const shotDistM = Math.max(52, Math.round(Math.hypot(finalX, finalZ - 9.2) * 1.08));
                    const headline = extraType === 'no_ball' ? `NB + FOUR! (+${totalBallRuns})` : `FOUR! ${shotDistM}m`;
                    const subline = extraType === 'no_ball'
                        ? `BOUNDARY + NO BALL • FREE HIT NEXT`
                        : `CRACKING BOUNDARY • ${shotDistM}m • 4 RUNS`;
                    this.triggerBanner(headline, '#ffb703', subline);
                    this.triggerLedAlert('#ffb703', `BOUNDARY FOUR!  •  +${totalBallRuns} RUNS  •  CRICKET POINTS  •  `);
                    this.spawn3DScoreSprite(`+${totalBallRuns}`, '#ffb703', 0, 2.8, 8);
                    this.spawnBounceRipple(finalX * 0.96, finalZ * 0.96, 0xffb703);
                    this.triggerCelebrationFX(finalX * 0.95, 2, finalZ * 0.95, 0xffb703);
                    this.addWagonLine(finalX, finalZ, 0xffb703);
                    this.signalUmpire('four');
                    this.ball.position.set(0, -5, 0);
                }
            });
        } else if (isWicket) {
            tl.to(this.ball.position, {
                x: 0.05,
                y: 0.55,
                z: 10.25,
                duration: 0.18,
                ease: 'power2.in',
                onComplete: () => {
                    this.explodeStumps();
                    this.triggerBanner('OUT!', '#ef4444', 'WICKET!');
                    this.triggerLedAlert('#ef4444', 'WICKET!  •  OUT!  •  STADIUM ALERT  •  ');
                    this.spawn3DScoreSprite('WICKET!', '#ef4444', 0, 3.0, 10);
                    this.triggerCelebrationFX(0, 2, 10.2, 0xef4444);
                    this.signalUmpire('out');
                    this.triggerCameraShake(0.65, 0.42);

                    // Bowler arms-up celebration
                    const bMeta = this.playerMeta['bowler'];
                    if (bMeta && bMeta.leftArmGroup && bMeta.rightArmGroup) {
                        gsap.to(bMeta.leftArmGroup.rotation, { x: -2.6, z: -0.5, duration: 0.35, yoyo: true, repeat: 1 });
                        gsap.to(bMeta.rightArmGroup.rotation, { x: -2.6, z: 0.5, duration: 0.35, yoyo: true, repeat: 1 });
                    }
                    this.ball.position.set(0, -5, 0);
                }
            });
        } else if (extraType === 'wide') {
            tl.to(this.ball.position, {
                x: finalX,
                y: 0.95,
                z: finalZ,
                duration: 0.3,
                ease: 'power1.out',
                onComplete: () => {
                    this.triggerBanner('WIDE!', '#f59e0b', 'WIDE BALL • +1 RUN');
                    this.triggerLedAlert('#f59e0b', 'WIDE BALL  •  +1 EXTRA RUN  •  ');
                    this.spawn3DScoreSprite('WD +1', '#f59e0b', 1.2, 2.6, 10);
                    this.signalUmpire('wide');
                    this.ball.position.set(0, -5, 0);
                }
            });
        } else if (runs === 0) {
            tl.to(this.ball.position, {
                x: finalX,
                y: 0.95,
                z: finalZ,
                duration: 0.28,
                ease: 'power1.out',
                onComplete: () => {
                    if (extraType === 'no_ball') {
                        this.triggerBanner('NO BALL!', '#f97316', '+1 RUN • FREE HIT NEXT BALL');
                        this.triggerLedAlert('#f97316', 'NO BALL!  •  FREE HIT COMING UP  •  ');
                        this.spawn3DScoreSprite('NB +1', '#f97316', 0, 2.6, 8);
                    } else {
                        this.spawn3DScoreSprite('DOT • 0', '#94a3b8', 0, 2.5, 9);
                    }
                    this.ball.position.set(0, -5, 0);
                }
            });
        } else {
            // 1, 2, 3, or 5 runs: arc cleanly into outfield & fielder chases
            const arcProgress = { t: 0 };
            tl.to(arcProgress, {
                t: 1,
                duration: 0.72,
                ease: 'power1.out',
                onStart: () => {
                    this.addWagonLine(finalX, finalZ, 0x00d4ff);
                    this.triggerFielderChase(finalX, finalZ, runs);
                },
                onUpdate: () => {
                    const pt = postShotCurve.getPoint(arcProgress.t);
                    this.ball.position.copy(pt);
                }
            });
        }

        // 6. Bowler walk back
        tl.to(bowler.position, {
            x: originalBowlerPos.x,
            z: originalBowlerPos.z,
            duration: 0.75
        }, '-=0.15');
    }

    spawnBounceRipple(x, z, colorHex = 0x00d4ff) {
        const ringGeom = new THREE.RingGeometry(0.1, 0.22, 24);
        ringGeom.rotateX(-Math.PI / 2);
        const ringMat = new THREE.MeshBasicMaterial({
            color: colorHex,
            side: THREE.DoubleSide,
            transparent: true,
            opacity: 0.9
        });
        const ring = new THREE.Mesh(ringGeom, ringMat);
        ring.position.set(x, 0.03, z);
        this.fieldGroup.add(ring);

        gsap.to(ring.scale, { x: 4.5, y: 4.5, z: 4.5, duration: 0.65, ease: 'power2.out' });
        gsap.to(ringMat, {
            opacity: 0,
            duration: 0.65,
            onComplete: () => {
                this.fieldGroup.remove(ring);
                ringGeom.dispose();
                ringMat.dispose();
            }
        });
    }

    addWagonLine(targetX, targetZ, colorHex) {
        if (this.wagonLines.length > 10) {
            const oldest = this.wagonLines.shift();
            this.fieldGroup.remove(oldest);
            if (oldest.geometry) oldest.geometry.dispose();
            if (oldest.material) oldest.material.dispose();
        }
        const pts = [
            new THREE.Vector3(0, 0.06, 9.2),
            new THREE.Vector3(targetX, 0.06, targetZ)
        ];
        const geom = new THREE.BufferGeometry().setFromPoints(pts);
        const mat = new THREE.LineBasicMaterial({
            color: colorHex,
            transparent: true,
            opacity: 0.5
        });
        const line = new THREE.Line(geom, mat);
        this.fieldGroup.add(line);
        this.wagonLines.push(line);
    }

    getShotAngleForRuns(runs) {
        const jitter = (Math.random() - 0.5) * 0.45;
        const angles = {
            1: Math.PI + 0.35 + jitter,
            2: Math.PI / 4 + jitter,
            3: -Math.PI / 5 + jitter,
            4: -Math.PI + 0.55 + jitter,
            6: Math.PI - 0.55 + jitter
        };
        return angles[runs] || (Math.PI + jitter);
    }

    drawTrajectoryLine(curve, runs = 0, isWicket = false) {
        if (this.ballTrail) {
            this.fieldGroup.remove(this.ballTrail);
            this._disposeGroup(this.ballTrail);
            this.ballTrail = null;
        }

        const color = isWicket ? 0xef4444 : (runs >= 6 ? 0xec4899 : (runs === 4 ? 0xffb703 : 0x38bdf8));
        const trailGroup = new THREE.Group();

        // Outer glowing Hawk-Eye broadcast ribbon
        const outerGeom = new THREE.TubeGeometry(curve, 52, runs >= 6 ? 0.24 : (runs === 4 ? 0.19 : 0.14), 8, false);
        const outerMat = new THREE.MeshBasicMaterial({
            color,
            transparent: true,
            opacity: 0.55,
            blending: THREE.AdditiveBlending,
            depthWrite: false
        });
        trailGroup.add(new THREE.Mesh(outerGeom, outerMat));

        // Inner bright white-hot tracer core
        const coreGeom = new THREE.TubeGeometry(curve, 52, runs >= 6 ? 0.08 : 0.055, 6, false);
        const coreMat = new THREE.MeshBasicMaterial({
            color: 0xffffff,
            transparent: true,
            opacity: 0.92,
            depthWrite: false
        });
        trailGroup.add(new THREE.Mesh(coreGeom, coreMat));

        this.ballTrail = trailGroup;
        this.fieldGroup.add(trailGroup);

        // Tint ball corona & point light to match shot energy
        if (this.ballLight) this.ballLight.color.setHex(color);

        gsap.to([outerMat, coreMat], {
            opacity: 0,
            duration: 1.35,
            delay: 2.35,
            onComplete: () => {
                if (this.ballTrail === trailGroup) {
                    this.fieldGroup.remove(trailGroup);
                    this._disposeGroup(trailGroup);
                    this.ballTrail = null;
                }
                if (this.ballLight) this.ballLight.color.setHex(0xffffff);
            }
        });
    }

    triggerCelebrationFX(x, y, z, colorHex) {
        const count = this.options.isMini ? 24 : 65;
        const geom = new THREE.SphereGeometry(0.16, 6, 6);
        for (let i = 0; i < count; i++) {
            const mat = new THREE.MeshBasicMaterial({
                color: i % 2 === 0 ? colorHex : 0xffffff,
                transparent: true,
                opacity: 1
            });
            const p = new THREE.Mesh(geom, mat);
            p.position.set(x, y, z);
            this.fieldGroup.add(p);

            const vx = (Math.random() - 0.5) * 14;
            const vy = 2 + Math.random() * 9;
            const vz = (Math.random() - 0.5) * 14;

            gsap.to(p.position, {
                x: x + vx,
                y: Math.max(0.2, y + vy),
                z: z + vz,
                duration: 1.1 + Math.random() * 0.4,
                ease: 'power2.out'
            });
            gsap.to(mat, {
                opacity: 0,
                duration: 1.2,
                onComplete: () => {
                    this.fieldGroup.remove(p);
                    mat.dispose();
                }
            });
        }
    }

    triggerLedAlert(hex, text) {
        this.drawLedPerimeterTexture(hex, text);
        this.ledFlashUntil = performance.now() + 2800;
    }

    triggerBanner(mainText, accentHex, subText = '') {
        if (this.options.isMini) return;
        const banner = document.createElement('div');
        banner.style.position = 'absolute';
        banner.style.top = '42%';
        banner.style.left = '50%';
        banner.style.opacity = '0';
        banner.style.zIndex = '25';
        banner.style.pointerEvents = 'none';
        banner.style.textAlign = 'center';
        banner.style.padding = '14px 38px';
        banner.style.borderRadius = '18px';
        banner.style.background = 'rgba(7, 15, 22, 0.9)';
        banner.style.border = `2px solid ${accentHex}`;
        banner.style.boxShadow = `0 0 40px ${accentHex}88, inset 0 0 24px ${accentHex}33`;
        banner.style.backdropFilter = 'blur(10px)';
        banner.innerHTML = `
            <div style="font-size: 2.5rem; font-weight: 900; letter-spacing: 0.12em; color: ${accentHex}; line-height: 1;">${mainText}</div>
            ${subText ? `<div style="font-size: 0.78rem; font-weight: 700; letter-spacing: 0.2em; color: #f8fafc; margin-top: 6px;">${subText}</div>` : ''}
        `;

        this.container.appendChild(banner);
        this.activeOverlayEls.push(banner);
        gsap.fromTo(
            banner,
            { opacity: 0, scale: 0.4, xPercent: -50, yPercent: -50 },
            { opacity: 1, scale: 1, xPercent: -50, yPercent: -50, duration: 0.35, ease: 'back.out(1.7)' }
        );
        gsap.to(banner, {
            opacity: 0,
            duration: 0.45,
            delay: 1.9,
            onComplete: () => banner.remove()
        });
    }

    explodeStumps() {
        this.stumps.striker.forEach((stump, idx) => {
            gsap.to(stump.position, {
                x: (idx - 1) * 0.9 + (Math.random() - 0.5) * 0.5,
                y: 1.6 + Math.random() * 0.6,
                z: 0.9 + Math.random() * 0.6,
                duration: 0.75,
                ease: 'power2.out'
            });
            gsap.to(stump.rotation, {
                x: Math.random() * 2.5,
                y: Math.random() * 2.5,
                z: Math.random() * 2.5,
                duration: 0.75
            });
        });

        // Ignite Zing Stump LEDs bright crimson
        this.stumpLedStrips.forEach(led => {
            if (led.material) {
                led.material.color.setHex(0xff2a4a);
                led.material.opacity = 1.0;
            }
        });

        this.bails.striker.forEach(bail => {
            if (bail.material && bail.material.emissive) {
                bail.material.emissive.setHex(0xef4444);
                bail.material.emissiveIntensity = 1.6;
            }
            gsap.to(bail.position, {
                x: (Math.random() - 0.5) * 1.8,
                y: 2.4 + Math.random() * 0.9,
                z: 1.4 + Math.random() * 0.9,
                duration: 0.85,
                ease: 'power2.out'
            });
            gsap.to(bail.rotation, {
                x: Math.random() * 4,
                y: Math.random() * 4,
                z: Math.random() * 4,
                duration: 0.85
            });
        });
    }

    resetWickets() {
        this.stumps.striker.forEach((stump, idx) => {
            stump.position.set([-0.15, 0, 0.15][idx], 0.41, 0);
            stump.rotation.set(0, 0, 0);
        });

        this.stumpLedStrips.forEach(led => {
            if (led.material) {
                led.material.color.setHex(0xf59e0b);
                led.material.opacity = 0.25;
            }
        });

        this.bails.striker.forEach((bail, idx) => {
            if (bail.material && bail.material.emissive) {
                bail.material.emissive.setHex(0xf59e0b);
                bail.material.emissiveIntensity = 0.25;
            }
            bail.position.set([-0.075, 0.075][idx], 0.837, 0);
            bail.rotation.set(0, 0, 0);
        });
    }

    triggerFielderChase(ballX, ballZ) {
        let nearestFielderId = null;
        let minDist = Infinity;

        Object.keys(this.players).forEach(id => {
            if (id === 'striker' || id === 'nonStriker' || id === 'bowler' || id === 'keeper') return;
            const pos = this.players[id].position;
            const dist = Math.hypot(pos.x - ballX, pos.z - ballZ);
            if (dist < minDist) {
                minDist = dist;
                nearestFielderId = id;
            }
        });

        if (nearestFielderId) {
            const fielder = this.players[nearestFielderId];
            const originalPos = { x: fielder.position.x, z: fielder.position.z };
            const runDuration = Math.min(Math.max(minDist * 0.042, 0.45), 1.05);

            fielder.lookAt(ballX, 0, ballZ);
            this.setPlayerRunning(nearestFielderId, true, 18);
            gsap.to(fielder.position, {
                x: ballX * 0.9,
                z: ballZ * 0.9,
                duration: runDuration,
                ease: 'power1.out',
                onComplete: () => {
                    this.setPlayerRunning(nearestFielderId, false);
                    fielder.lookAt(0, 0, 14);
                    gsap.to(this.ball.position, {
                        x: 0,
                        y: 1.05,
                        z: 14,
                        duration: 0.5,
                        ease: 'sine.out',
                        onComplete: () => {
                            this.ball.position.set(0, -5, 0);
                            fielder.lookAt(originalPos.x, 0, originalPos.z);
                            this.setPlayerRunning(nearestFielderId, true, 14);
                            gsap.to(fielder.position, {
                                x: originalPos.x,
                                z: originalPos.z,
                                duration: runDuration,
                                ease: 'power1.inOut',
                                onComplete: () => {
                                    this.setPlayerRunning(nearestFielderId, false);
                                    fielder.lookAt(0, 0, 10);
                                }
                            });
                        }
                    });
                }
            });
        }
    }

    triggerBatsmenRuns(runs, extraType = 'none', totalBallRuns = runs) {
        const striker = this.players['striker'];
        const nonStriker = this.players['nonStriker'];
        if (!striker || !nonStriker) return;

        const runCount = Math.min(Math.max(runs, 0), 5);
        if (runCount <= 0) return;

        const tracker = this.showPitchRunTracker(runCount, extraType);
        let completed = 0;

        const runCycle = (remaining) => {
            if (remaining <= 0) {
                this.setPlayerRunning('striker', false);
                this.setPlayerRunning('nonStriker', false);
                // Face along the pitch after completing runs
                striker.rotation.y = striker.position.z > 0 ? Math.PI : 0;
                nonStriker.rotation.y = nonStriker.position.z > 0 ? Math.PI : 0;

                const finalScoreText = extraType === 'no_ball'
                    ? `NB + ${runCount} (+${totalBallRuns})`
                    : (runCount === 1 ? '1 RUN' : `${runCount} RUNS`);
                this.triggerLedAlert('#15d17a', `${finalScoreText.toUpperCase()}  •  GREAT RUNNING BETWEEN THE WICKETS  •  `);
                if (tracker) tracker.finish();
                return;
            }

            const strikerGoingToBowlerEnd = striker.position.z > 0;
            const strikerTargetZ = strikerGoingToBowlerEnd ? -9.0 : 9.0;
            const nonStrikerTargetZ = nonStriker.position.z > 0 ? -9.0 : 9.0;

            // Separate running lanes on the pitch so batsmen never overlap
            const strikerLaneX = 1.05;
            const nonStrikerLaneX = -1.05;

            striker.lookAt(strikerLaneX, 0, strikerTargetZ);
            nonStriker.lookAt(nonStrikerLaneX, 0, nonStrikerTargetZ);
            this.setPlayerRunning('striker', true, 18);
            this.setPlayerRunning('nonStriker', true, 18);

            let finishedCount = 0;
            const onBothReached = () => {
                finishedCount++;
                if (finishedCount < 2) return;

                completed++;
                this.spawnCreasePulse(9.0, 0x15d17a);
                this.spawnCreasePulse(-9.0, 0x15d17a);
                this.spawn3DScoreSprite(`+${completed}`, '#15d17a', 0, 2.5, 0);
                if (tracker) tracker.markRun(completed);

                if (remaining > 1) {
                    // Quick crease turn-around before next run
                    runCycle(remaining - 1);
                } else {
                    runCycle(0);
                }
            };

            gsap.to(striker.position, {
                x: strikerLaneX,
                z: strikerTargetZ,
                duration: 0.78,
                ease: 'power1.inOut',
                onComplete: onBothReached
            });

            gsap.to(nonStriker.position, {
                x: nonStrikerLaneX,
                z: nonStrikerTargetZ,
                duration: 0.78,
                ease: 'power1.inOut',
                onComplete: onBothReached
            });
        };

        runCycle(runCount);
    }

    updateResponsiveFov(width, height) {
        if (!this.camera) return;
        const aspect = Math.max(width / Math.max(height, 1), 0.5);
        const baseFov = 44;
        const targetAspect = 1.35;
        if (aspect < targetAspect) {
            const baseHalfRad = THREE.MathUtils.degToRad(baseFov / 2);
            const adjustedHalfRad = Math.atan(Math.tan(baseHalfRad) * (targetAspect / aspect));
            this.camera.fov = Math.min(68, THREE.MathUtils.radToDeg(adjustedHalfRad * 2));
        } else {
            this.camera.fov = baseFov;
        }
        this.camera.aspect = aspect;
        this.camera.updateProjectionMatrix();
    }

    updateLabelDensity(width) {
        if (!this.playerLabels) return;
        const isCompact = width < 640;
        const isUltraCompact = width < 480;
        Object.keys(this.playerLabels).forEach(id => {
            const labelObj = this.playerLabels[id];
            if (!labelObj || !labelObj.element) return;
            const el = labelObj.element;
            const isKeyRole = (id === 'striker' || id === 'nonStriker' || id === 'bowler' || id === 'keeper');
            el.style.fontSize = this.options.isMini ? '9px' : (isCompact ? '9.5px' : '11px');
            el.style.padding = this.options.isMini ? '2px 7px' : (isCompact ? '2px 6px' : '3px 9px');
            el.style.gap = isCompact ? '3px' : '5px';
            if (labelObj.tagSpan) {
                labelObj.tagSpan.style.fontSize = this.options.isMini ? '8px' : (isCompact ? '8px' : '9px');
                labelObj.tagSpan.style.padding = isCompact ? '1px 4px' : '1px 5px';
            }
            if (labelObj.nameSpan) {
                labelObj.nameSpan.style.display = (isUltraCompact && !isKeyRole) ? 'none' : 'inline';
            }
        });
    }

    onResize() {
        if (!this.container || !this.renderer || !this.camera) return;
        const width = this.container.clientWidth || 400;
        const height = this.container.clientHeight || 300;
        this._viewW = width;
        this._viewH = height;
        this.updateResponsiveFov(width, height);
        this.updateLabelDensity(width);
        this.renderer.setSize(width, height);
    }

    animate() {
        this._rafId = requestAnimationFrame(this._boundAnimate);
        if (document.hidden) return;
        const t = this.clock.getElapsedTime();

        // Drone orbit & cinematic Follow-Ball Action Cam (zero per-frame allocs)
        if (this.currentCameraView === 'drone' && this.camera) {
            this.droneAngle += 0.0028;
            const radius = 64;
            this.camera.position.set(
                Math.cos(this.droneAngle) * radius,
                28 + Math.sin(t * 0.4) * 4,
                Math.sin(this.droneAngle) * radius
            );
            this.camera.lookAt(0, 3, 0);
        } else if (this.currentCameraView === 'follow' && this.camera && this.ball) {
            const ballActive = this.isAnimating && this.ball.position.y > 0.05;
            if (ballActive) {
                this._followTargetPos.set(
                    this.ball.position.x * 0.65 + 14,
                    Math.max(5.5, this.ball.position.y + 7.5),
                    this.ball.position.z * 0.55 - 19
                );
                this._followTargetLook.copy(this.ball.position);
            } else {
                this._followTargetPos.set(24, 16, -34);
                this._followTargetLook.set(0, 1.4, 6);
            }
            this.camera.position.lerp(this._followTargetPos, 0.08);
            this._followLook.lerp(this._followTargetLook, 0.14);
            this.camera.lookAt(this._followLook);
        } else if (this.controls && this.controls.enabled) {
            this.controls.update();
        }

        // Subtle floodlight dust/haze & cloud drift for lifelike stadium atmosphere
        if (this.stadiumHaze && this.stadiumHaze.visible) {
            this.stadiumHaze.rotation.y = t * 0.015;
        }
        if (this.cloudGroup && this.cloudGroup.visible) {
            this.cloudGroup.rotation.y = t * 0.008;
        }

        // Scroll LED perimeter texture smoothly
        if (this.ledTexture) {
            this.ledTexture.offset.x = (t * 0.05) % 1;
            if (this.ledFlashUntil > 0 && performance.now() > this.ledFlashUntil) {
                this.ledFlashUntil = 0;
                this.drawLedPerimeterTexture('#15d17a');
            }
        }

        // Subtle athletic idle breathing or active sprint stride on players
        Object.keys(this.playerMeta).forEach(id => {
            const meta = this.playerMeta[id];
            if (!meta) return;

            if (meta.isRunning) {
                const s = Math.sin(t * (meta.runSpeed || 16) + meta.phase);
                const bounce = Math.abs(s) * 0.1;
                if (meta.bodyGroup) {
                    meta.bodyGroup.position.y = bounce;
                    meta.bodyGroup.rotation.x = 0.18;
                }
                if (meta.leftLeg) meta.leftLeg.rotation.x = s * 0.82;
                if (meta.rightLeg) meta.rightLeg.rotation.x = -s * 0.82;
                if (meta.leftArmGroup) meta.leftArmGroup.rotation.x = -s * 0.65 - 0.35;
                if (meta.rightArmGroup) meta.rightArmGroup.rotation.x = s * 0.65 - 0.35;
            } else if (meta.bodyGroup) {
                const baseY = meta.role === 'keeper' ? -0.22 : 0;
                meta.bodyGroup.position.y = baseY + Math.sin(t * 2.4 + meta.phase) * 0.018;
            }

            if (meta.halo && (id === 'striker' || id === 'bowler')) {
                const s = 1 + Math.sin(t * 3.5) * 0.08;
                meta.halo.scale.set(s, s, 1);
            }
        });

        if (this.labelsVisible) {
            this.updateLabels();
        }

        this.renderer.render(this.scene, this.camera);
    }

    updateLabels() {
        const tempV = this._labelVec;
        const widthHalf = (this._viewW || 400) * 0.5;
        const heightHalf = (this._viewH || 300) * 0.5;
        const maxX = this._viewW - 24;
        const maxY = this._viewH - 24;

        Object.keys(this.playerLabels).forEach(id => {
            const labelObj = this.playerLabels[id];
            labelObj.group.getWorldPosition(tempV);
            tempV.y += 2.15;
            tempV.project(this.camera);

            const el = labelObj.element;
            if (tempV.z > 1 || tempV.z < -1) {
                if (labelObj._lastVis !== 0) {
                    el.style.opacity = '0';
                    el.style.pointerEvents = 'none';
                    labelObj._lastVis = 0;
                }
                return;
            }

            const x = Math.round(((tempV.x * widthHalf) + widthHalf) * 2) * 0.5;
            const y = Math.round((-(tempV.y * heightHalf) + heightHalf) * 2) * 0.5;
            if (labelObj._lastX === x && labelObj._lastY === y) return;
            labelObj._lastX = x;
            labelObj._lastY = y;

            const outOfBounds = x < 24 || x > maxX || y < 24 || y > maxY;
            const vis = outOfBounds ? 1 : 2;
            if (labelObj._lastVis !== vis) {
                el.style.opacity = outOfBounds ? '0.2' : '1';
                el.style.pointerEvents = (this.options.isMini || outOfBounds) ? 'none' : 'auto';
                labelObj._lastVis = vis;
            }
            el.style.left = `${x}px`;
            el.style.top = `${y}px`;
        });
    }
}
