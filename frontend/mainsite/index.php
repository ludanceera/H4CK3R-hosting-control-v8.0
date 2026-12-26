<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>CursedThem | Веб-разработчик / Темный маг кода</title>
  <!-- Подключение шрифтов: современный гротеск и моноширинный для акцентов -->
  <link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,300;14..32,400;14..32,600;14..32,700;14..32,800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
  <!-- Font Awesome 6 (free icons) -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
  <style>
    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }

    body {
      background-color: #0a0a0f;
      font-family: 'Inter', sans-serif;
      color: #eef4ff;
      line-height: 1.5;
      scroll-behavior: smooth;
      overflow-x: hidden;
    }

    /* кастомный скролл */
    ::-webkit-scrollbar {
      width: 6px;
    }
    ::-webkit-scrollbar-track {
      background: #0f0f17;
    }
    ::-webkit-scrollbar-thumb {
      background: #c084fc;
      border-radius: 8px;
    }

    /* общие контейнеры */
    .container {
      max-width: 1300px;
      margin: 0 auto;
      padding: 0 24px;
    }

    /* глитч-эффекты для заголовков */
    .glitch-text {
      position: relative;
      font-size: clamp(2.8rem, 8vw, 5.5rem);
      font-weight: 800;
      letter-spacing: -0.02em;
      color: #f0f3ff;
      text-transform: uppercase;
      text-shadow: 0.05em 0 0 rgba(255, 0, 100, 0.6), -0.05em -0.025em 0 rgba(0, 255, 255, 0.6);
      animation: glitch-skew 3s infinite linear alternate-reverse;
    }

    @keyframes glitch-skew {
      0% { transform: skew(0deg, 0deg); text-shadow: 0.05em 0 0 #ff006e, -0.05em -0.025em 0 #00f7ff; }
      95% { transform: skew(0deg, 0deg); text-shadow: 0.05em 0 0 #ff006e, -0.05em -0.025em 0 #00f7ff; }
      96% { transform: skew(2deg, 1deg); text-shadow: -0.05em 0 0 #ff006e, 0.05em 0.025em 0 #00f7ff; }
      97% { transform: skew(-1deg, -0.5deg); text-shadow: 0.03em 0 0 #ff006e, -0.03em -0.02em 0 cyan; }
      100% { transform: skew(0deg, 0deg); }
    }

    /* градиентные границы */
    .gradient-border {
      background: linear-gradient(135deg, #1e1a2f, #0b0b12);
      border: 1px solid rgba(192, 132, 252, 0.3);
      border-radius: 2rem;
      transition: all 0.3s ease;
    }
    .gradient-border:hover {
      border-color: #c084fc;
      box-shadow: 0 0 18px rgba(192, 132, 252, 0.2);
    }

    /* кнопки */
    .btn {
      display: inline-flex;
      align-items: center;
      gap: 12px;
      padding: 12px 28px;
      font-weight: 600;
      font-size: 1rem;
      font-family: 'JetBrains Mono', monospace;
      border-radius: 40px;
      transition: 0.25s ease;
      cursor: pointer;
      text-decoration: none;
      background: rgba(20, 20, 35, 0.8);
      backdrop-filter: blur(4px);
      border: 1px solid rgba(192, 132, 252, 0.5);
      color: #e2e8ff;
    }
    .btn-primary {
      background: linear-gradient(95deg, #7c3aed, #c084fc);
      border: none;
      color: white;
      box-shadow: 0 4px 14px 0 rgba(124, 58, 237, 0.4);
    }
    .btn-primary:hover {
      transform: translateY(-3px);
      box-shadow: 0 10px 25px -5px rgba(124, 58, 237, 0.6);
      background: linear-gradient(95deg, #8b5cf6, #d946ef);
    }
    .btn-outline:hover {
      background: rgba(192, 132, 252, 0.15);
      border-color: #c084fc;
      transform: translateY(-2px);
    }

    /* Header / Nav */
    .navbar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 1.2rem 0;
      flex-wrap: wrap;
      gap: 20px;
    }
    .logo {
      font-size: 1.9rem;
      font-weight: 800;
      font-family: 'JetBrains Mono', monospace;
      background: linear-gradient(130deg, #c084fc, #a855f7);
      -webkit-background-clip: text;
      background-clip: text;
      color: transparent;
      letter-spacing: -1px;
    }
    .nav-links {
      display: flex;
      gap: 2rem;
      flex-wrap: wrap;
    }
    .nav-links a {
      text-decoration: none;
      color: #cbd5e6;
      font-weight: 500;
      transition: 0.2s;
      font-size: 1rem;
    }
    .nav-links a:hover {
      color: #c084fc;
      text-shadow: 0 0 4px #c084fc;
    }

    /* hero секция */
    .hero {
      min-height: 85vh;
      display: flex;
      align-items: center;
      padding: 2rem 0 4rem;
    }
    .hero-grid {
      display: flex;
      flex-wrap: wrap;
      gap: 2rem;
      justify-content: space-between;
      align-items: center;
    }
    .hero-content {
      flex: 1.2;
      min-width: 280px;
    }
    .hero-badge {
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.85rem;
      background: rgba(192, 132, 252, 0.2);
      display: inline-block;
      padding: 6px 14px;
      border-radius: 60px;
      margin-bottom: 1rem;
      backdrop-filter: blur(2px);
      border-left: 3px solid #c084fc;
    }
    .hero-title {
      font-size: clamp(2.2rem, 6vw, 4rem);
      font-weight: 800;
      line-height: 1.2;
      margin: 1rem 0 1.2rem;
    }
    .highlight {
      color: #c084fc;
      text-shadow: 0 0 6px rgba(192,132,252,0.5);
    }
    .hero-desc {
      font-size: 1.1rem;
      color: #a0afc5;
      max-width: 550px;
      margin-bottom: 2rem;
    }
    .btn-group {
      display: flex;
      flex-wrap: wrap;
      gap: 1rem;
    }
    .hero-stats {
      display: flex;
      gap: 2rem;
      margin-top: 2rem;
      flex-wrap: wrap;
    }
    .stat {
      display: flex;
      flex-direction: column;
    }
    .stat-number {
      font-size: 1.8rem;
      font-weight: 800;
      font-family: 'JetBrains Mono', monospace;
      color: #c084fc;
    }
    .hero-visual {
      flex: 0.9;
      display: flex;
      justify-content: center;
      position: relative;
    }
    .code-card {
      background: #0e0e17cc;
      backdrop-filter: blur(12px);
      border-radius: 2rem;
      padding: 1.2rem;
      width: 100%;
      max-width: 380px;
      border: 1px solid rgba(192,132,252,0.4);
      box-shadow: 0 20px 35px -12px black;
    }
    .code-card pre {
      font-family: 'JetBrains Mono', monospace;
      font-size: 0.8rem;
      color: #b9c7db;
      overflow-x: auto;
    }
    .code-card .tag {
      color: #c084fc;
    }
    .code-card .key {
      color: #7dd3fc;
    }

    /* секция услуг / стек */
    .section {
      padding: 5rem 0;
    }
    .section-title {
      font-size: clamp(1.8rem, 4vw, 2.5rem);
      font-weight: 700;
      margin-bottom: 1rem;
      text-align: center;
    }
    .section-sub {
      text-align: center;
      color: #8a9ac0;
      margin-bottom: 3rem;
      font-size: 1.1rem;
    }
    .skills-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
      gap: 2rem;
    }
    .skill-card {
      background: #111118;
      border-radius: 1.8rem;
      padding: 2rem 1.5rem;
      transition: all 0.3s;
      border: 1px solid #25253a;
      text-align: center;
    }
    .skill-card:hover {
      border-color: #c084fc;
      transform: translateY(-8px);
      background: #13131e;
    }
    .skill-icon {
      font-size: 2.8rem;
      color: #c084fc;
      margin-bottom: 1rem;
    }
    .skill-card h3 {
      font-size: 1.5rem;
      margin-bottom: 1rem;
    }
    .skill-tags {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 8px;
      margin-top: 1rem;
    }
    .skill-tags span {
      background: #1e1a2f;
      padding: 4px 12px;
      border-radius: 30px;
      font-size: 0.75rem;
      font-family: monospace;
      color: #cdd9ff;
    }

    /* проекты */
    .projects-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
      gap: 2rem;
    }
    .project-card {
      background: #0f0f18;
      border-radius: 1.5rem;
      overflow: hidden;
      transition: all 0.3s;
      border: 1px solid #26263b;
    }
    .project-card:hover {
      border-color: #c084fc;
      transform: translateY(-5px);
      box-shadow: 0 20px 30px -15px rgba(0,0,0,0.6);
    }
    .project-img-place {
      height: 180px;
      background: linear-gradient(145deg, #1e1a3a, #0c0b14);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 3rem;
      color: #c084fc;
    }
    .project-info {
      padding: 1.5rem;
    }
    .project-info h3 {
      font-size: 1.4rem;
      margin-bottom: 0.5rem;
    }
    .project-links {
      display: flex;
      gap: 1rem;
      margin-top: 1.2rem;
    }
    .project-links a {
      color: #b7c3e6;
      transition: 0.2s;
      font-size: 0.9rem;
      text-decoration: none;
    }
    .project-links a:hover {
      color: #c084fc;
    }

    /* контактная секция */
    .contact-flex {
      display: flex;
      flex-wrap: wrap;
      gap: 3rem;
      background: #0b0b12;
      border-radius: 2rem;
      padding: 2.5rem;
      border: 1px solid #2a2a3c;
      justify-content: space-between;
    }
    .contact-info {
      flex: 1;
    }
    .contact-info h3 {
      font-size: 1.8rem;
      margin-bottom: 1rem;
    }
    .contact-detail {
      margin: 1.5rem 0;
      display: flex;
      align-items: center;
      gap: 1rem;
      font-family: monospace;
    }
    .social-links {
      display: flex;
      gap: 1.5rem;
      margin-top: 2rem;
    }
    .social-links a {
      font-size: 1.8rem;
      color: #b9c2dc;
      transition: 0.2s;
    }
    .social-links a:hover {
      color: #c084fc;
      transform: scale(1.1);
    }
    .contact-form {
      flex: 1;
      display: flex;
      flex-direction: column;
      gap: 1rem;
    }
    .contact-form input, .contact-form textarea {
      background: #111117;
      border: 1px solid #2c2c40;
      padding: 12px 18px;
      border-radius: 28px;
      color: white;
      font-family: inherit;
      resize: none;
    }
    .contact-form input:focus, .contact-form textarea:focus {
      outline: none;
      border-color: #c084fc;
    }
    footer {
      text-align: center;
      padding: 2rem;
      border-top: 1px solid #1f1f2e;
      font-size: 0.85rem;
      color: #6f7a9a;
    }

    /* адаптивность */
    @media (max-width: 900px) {
      .hero-grid {
        flex-direction: column;
        text-align: center;
      }
      .hero-desc {
        margin-left: auto;
        margin-right: auto;
      }
      .btn-group {
        justify-content: center;
      }
      .hero-stats {
        justify-content: center;
      }
      .navbar {
        flex-direction: column;
      }
      .contact-flex {
        flex-direction: column;
      }
    }
    @media (max-width: 550px) {
      .container {
        padding: 0 20px;
      }
      .project-card {
        margin: 0;
      }
    }
    /* анимированный фон градиент */
    .bg-glow {
      position: fixed;
      top: 0;
      left: 0;
      width: 100%;
      height: 100%;
      z-index: -2;
      background: radial-gradient(circle at 20% 30%, #0d0b1a, #030103);
    }
    .cursor-glow {
      position: fixed;
      width: 300px;
      height: 300px;
      background: radial-gradient(circle, rgba(192,132,252,0.15) 0%, rgba(0,0,0,0) 70%);
      border-radius: 50%;
      pointer-events: none;
      z-index: -1;
      transition: transform 0.1s;
    }
  </style>
</head>
<body>
<div class="bg-glow"></div>
<div class="cursor-glow" id="cursorGlow"></div>

<main>
  <div class="container">
    <!-- навигация -->
    <nav class="navbar">
      <div class="logo">{ cursedthem.dev }</div>
      <div class="nav-links">
        <a href="#home">#home</a>
        <a href="#skills">#стек</a>
        <a href="#projects">#проекты</a>
        <a href="#contact">#контакт</a>
      </div>
    </nav>
  </div>

  <!-- Hero секция (home) -->
  <section id="home">
    <div class="container hero">
      <div class="hero-grid">
        <div class="hero-content">
          <div class="hero-badge">
            <i class="fas fa-skull"></i>  cursed_theme // dark architect
          </div>
          <div class="hero-title">
            <span class="glitch-text">CursedThem</span><br>
            <span style="font-size: 0.5em; display: block; margin-top: 6px;">веб-разработчик &<span class="highlight">  магия кода</span></span>
          </div>
          <p class="hero-desc">
            Создаю цифровые измерения с душой и глитчем. Фронтенд-алхимик, реактивный ниндзя, дизайн-инквизитор. 
            Превращаю идеи в адаптивные, быстрые и завораживающие интерфейсы.
          </p>
          <div class="btn-group">
            <a href="#contact" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Связаться</a>
            <a href="#projects" class="btn btn-outline"><i class="fas fa-code-branch"></i> Портфолио</a>
          </div>
          <div class="hero-stats">
            <div class="stat"><span class="stat-number">5+</span><span>лет опыта</span></div>
            <div class="stat"><span class="stat-number">30+</span><span>проектов</span></div>
            <div class="stat"><span class="stat-number">100%</span><span>адаптивность</span></div>
          </div>
        </div>
        <div class="hero-visual">
          <div class="code-card">
            <pre>
<span class="tag">&lt;developer&gt;</span>
  <span class="key">alias:</span> <span style="color:#f0f">"cursedthem"</span>
  <span class="key">stack:</span> [React, Vue, Node, Three.js]
  <span class="key">superpower:</span> <span style="color:#7dd3fc">"Pixel Perfect Dark Magic"</span>
  <span class="key">status:</span> <span style="color:#4ade80">available_for_quest</span>
<span class="tag">&lt;/developer&gt;</span>
            </pre>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Стек и навыки -->
  <section id="skills">
    <div class="container section">
      <h2 class="section-title">⚡ заклинания & технологии</h2>
      <div class="section-sub">Инструменты, которыми я проклинаю баги и творю интерфейсы</div>
      <div class="skills-grid">
        <div class="skill-card">
          <div class="skill-icon"><i class="fab fa-react"></i></div>
          <h3>Frontend Core</h3>
          <div class="skill-tags"><span>React</span><span>Vue</span><span>TypeScript</span><span>Next.js</span></div>
        </div>
        <div class="skill-card">
          <div class="skill-icon"><i class="fas fa-mobile-alt"></i></div>
          <h3>Адаптивный дизайн</h3>
          <div class="skill-tags"><span>Tailwind</span><span>CSS Grid</span><span>Framer Motion</span><span>Mobile First</span></div>
        </div>
        <div class="skill-card">
          <div class="skill-icon"><i class="fas fa-dragon"></i></div>
          <h3>Бэкенд & API</h3>
          <div class="skill-tags"><span>Node.js</span><span>Express</span><span>GraphQL</span><span>MongoDB</span></div>
        </div>
        <div class="skill-card">
          <div class="skill-icon"><i class="fas fa-cubes"></i></div>
          <h3>Трёхмерная магия</h3>
          <div class="skill-tags"><span>Three.js</span><span>WebGL</span><span>Canvas</span><span>GSAP</span></div>
        </div>
      </div>
    </div>
  </section>

  <!-- Проекты -->
  <section id="projects">
    <div class="container section">
      <h2 class="section-title">🌀 избранные ритуалы (проекты)</h2>
      <div class="section-sub">Работы, в которые вложена частица темной души</div>
      <div class="projects-grid">
        <div class="project-card">
          <div class="project-img-place"><i class="fas fa-ghost fa-3x"></i></div>
          <div class="project-info">
            <h3>NecroStore</h3>
            <p>E-commerce платформа для мистических товаров. React, Redux Toolkit, адаптивная верстка с ритуалами анимации.</p>
            <div class="project-links"><a href="#"><i class="fab fa-github"></i> code</a><a href="#"><i class="fas fa-external-link-alt"></i> demo</a></div>
          </div>
        </div>
        <div class="project-card">
          <div class="project-img-place"><i class="fas fa-cloud-moon fa-3x"></i></div>
          <div class="project-info">
            <h3>HexGrid Studio</h3>
            <p>Генератор портфолио для креаторов с three.js фоном и глитч-эффектами. Адаптив, микро-анимации.</p>
            <div class="project-links"><a href="#"><i class="fab fa-github"></i> code</a><a href="#"><i class="fas fa-external-link-alt"></i> demo</a></div>
          </div>
        </div>
        <div class="project-card">
          <div class="project-img-place"><i class="fas fa-terminal fa-3x"></i></div>
          <div class="project-info">
            <h3>Cursed CLI</h3>
            <p>Интерактивный терминал-портфолио с неоновой темой. Node.js + chalk + inquirer, адаптивный веб-клон.</p>
            <div class="project-links"><a href="#"><i class="fab fa-github"></i> code</a><a href="#"><i class="fas fa-external-link-alt"></i> demo</a></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Контакт -->
  <section id="contact">
    <div class="container section">
      <h2 class="section-title">✧ связь с тёмным повелителем ✧</h2>
      <div class="section-sub">Готов обсудить твой проект или просто поболтать о магии кода</div>
      <div class="contact-flex">
        <div class="contact-info">
          <h3>Напиши <span class="highlight">CursedThem</span></h3>
          <p>Предпочитаю тёмные каналы связи, но и стандартные работают.</p>
          <div class="contact-detail"><i class="fas fa-envelope" style="color:#c084fc"></i> cursedthem@devilcode.io</div>
          <div class="contact-detail"><i class="fab fa-discord"></i> cursedthem#1337</div>
          <div class="social-links">
            <a href="#"><i class="fab fa-github"></i></a>
            <a href="#"><i class="fab fa-telegram"></i></a>
            <a href="#"><i class="fab fa-twitter"></i></a>
            <a href="#"><i class="fab fa-linkedin-in"></i></a>
          </div>
        </div>
        <form class="contact-form" id="demoForm">
          <input type="text" placeholder="Твоё имя / ник" required>
          <input type="email" placeholder="Email / способ связи" required>
          <textarea rows="4" placeholder="Опиши идею, проклятие или проект..."></textarea>
          <button type="submit" class="btn btn-primary" style="border:none; cursor:pointer;"><i class="fas fa-skull"></i> отправить послание</button>
        </form>
      </div>
    </div>
  </section>

  <footer>
    <p>© 2025 CursedThem — все права защищены темными силами. Адаптивный hex-дизайн / cursed edition.</p>
  </footer>
</main>

<script>
  // эффект движения мыши за градиентом
  const glow = document.getElementById('cursorGlow');
  document.addEventListener('mousemove', (e) => {
    if(glow) {
      glow.style.transform = `translate(${e.clientX - 150}px, ${e.clientY - 150}px)`;
    }
  });

  // плавная прокрутка для навигации
  document.querySelectorAll('.nav-links a, .btn-primary[href="#contact"], .btn-outline[href="#projects"]').forEach(anchor => {
    anchor.addEventListener('click', function(e) {
      const targetId = this.getAttribute('href');
      if(targetId && targetId.startsWith('#')) {
        e.preventDefault();
        const targetElem = document.querySelector(targetId);
        if(targetElem) {
          targetElem.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      }
    });
  });

  // демо-уведомление для формы
  const form = document.getElementById('demoForm');
  if(form) {
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      alert('🖤 Твое послание ушло сквозь измерение! CursedThem свяжется с тобой в ближайшее время (в реальности это демо, но макет красивый).');
      form.reset();
    });
  }

  // дополнительная адаптивная обработка, глитч на карточках (чисто эстетика)
  const cards = document.querySelectorAll('.skill-card, .project-card');
  cards.forEach(card => {
    card.addEventListener('mouseenter', () => {
      card.style.transition = 'all 0.2s cubic-bezier(0.2, 0.9, 0.4, 1.1)';
    });
  });
</script>
</body>
</html>