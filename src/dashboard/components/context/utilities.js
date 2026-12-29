/**
 * Load all scripts.
 * @param {url} script url
 */
export const addScripts = (scripts) => {
    let fragment = document.createDocumentFragment();
    [...scripts].forEach((scirpt) => {
        if (true !== window.localStorage.getItem(scirpt)) {
            let tag = document.createElement("script");
            tag.async = true;
            tag.src = scirpt;
            fragment.appendChild(tag);
            window.localStorage.setItem(scirpt, true);
        }
    });
    document.body.appendChild(fragment)
};

/**
 * TTS-333: fetch with the page's REST nonce. When WordPress refuses that nonce
 * (403 rest_cookie_invalid_nonce), get a fresh one from WordPress once, keep it for
 * later requests, and send the same request once more. Other answers are returned
 * as they are. Dashboard only: front-end pages carry no admin_url, so no retry there.
 * Free and Pro each hold a copy of this function: change both.
 */
export const fetchWithNonce = async (url, options = {}) => {
    const send = () => fetch(url, {
        ...options,
        headers: { ...options.headers, 'X-WP-Nonce': window.ttsObj?.rest_nonce ?? window.ttsObjPro?.rest_nonce },
    });

    const response = await send();
    const adminUrl = window.ttsObj?.admin_url ?? window.ttsObjPro?.admin_url;
    if (403 !== response.status || !adminUrl) {
        return response;
    }
    const error = await response.clone().json().catch(() => null);
    if ('rest_cookie_invalid_nonce' !== error?.code) {
        return response;
    }

    const nonce = await fetch(adminUrl + 'admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })
        .then((res) => (res.ok ? res.text() : ''))
        .then((text) => text.trim())
        .catch(() => '');
    // WordPress answers "0" when the login has ended.
    if (!/^[0-9a-f]{10}$/.test(nonce)) {
        return response;
    }
    [window.ttsObj, window.ttsObjPro, window.tta_obj].forEach((data) => {
        if (data) {
            data.rest_nonce = nonce;
        }
    });

    return send();
};

/**
 * Post data method.
 * @param {url} url api url
 * @param {method} method request type
 * @returns
 */
export const postData = async (url = "", data = {}, $method = "POST") => {
    // Default options are marked with *

    let response = '';
    if ($method === 'GET') {
        response = await fetchWithNonce(url, {
            method: $method, // *GET, POST, PUT, DELETE, etc.
        });
    } else {
        response = await fetchWithNonce(url, {
            method: $method, // *GET, POST, PUT, DELETE, etc.
            body: data, // body data type must match "Content-Type" header
        });
    }

    const responseData = await response.json(); // parses JSON response into native JavaScript objects

    return responseData;
};

/**
 * TTS-333: true when WordPress answered with an error ({ code, message, data: { status } })
 * instead of data. That "data" holds only the error status: never keep it as settings.
 */
export const isRestError = (res) => 'string' === typeof res?.code && Number(res?.data?.status) >= 400;

/**
 * TTS-333: addresses whose settings could not be loaded. Their screen shows
 * defaults, so a save there would replace the site's own settings.
 * Free and Pro each hold a copy of this: change both.
 */
const notLoaded = new Set();

/**
 * Post data method.
 * @param {url} url api url
 * @param {method} method request type
 * @returns
 */
export const postWithoutImage = async (url = "", data = {}) => {
    const method = data?.get?.('method');
    if ('post' === method && notLoaded.has(url)) {
        throw Object.assign(new Error('Settings not loaded'), { notLoaded: true });
    }
    if ('get' === method) {
        notLoaded.add(url); // Until the answer is known to be data.
    }

    // Default options are marked with *
    const response = await fetchWithNonce(url, {
        // headers: {
        //   "Content-Type": "application/json",
        // },
        method: "POST", // *GET, POST, PUT, DELETE, etc.
        body: data, // body data type must match "Content-Type" header
    });
    const responseData = await response.json(); // parses JSON response into native JavaScript objects

    if (!isRestError(responseData)) {
        notLoaded.delete(url);
    } else if ('post' === method) {
        // A refused save goes to the screen's catch, so it is never shown or kept as saved settings.
        throw new Error(responseData.message || responseData.code);
    }

    return responseData;
};

/**
 * TTS-361: add a query string to a REST URL. Plain-permalink sites use
 * index.php?rest_route=/..., where a second "?" would 404 the request.
 * @param {string} url REST URL.
 * @param {string} query Query string without the leading "?".
 * @returns {string} The full URL.
 */
export const withQuery = (url, query) => url + (url.includes("?") ? "&" : "?") + query;

/**
 * get data methon
 * @param {url} url api url
 * @returns  data mixed.
 */
export const getData = async (url = "") => {
    const response = await fetchWithNonce(url);
    const data = await response.json();
    return data; // parses JSON response into native JavaScript objects
};


let lastUrl = window.location.pathname;
let componentName = "";

new MutationObserver(() => {
    const url = window.location.pathname;
    if (url !== lastUrl) {
        lastUrl = url;
        componentName = getName(lastUrl);
    }
}).observe(document, { subtree: true, childList: true });

/**
 * Get component name
 */
export const getComponentName = () => {
    return componentName ? componentName : getName(window.location.pathname);
};

export const sliceComponentName = () => {
    let component = getComponentName().replace(/\s/g, "").trim().split("/");

    return component[component.length - 1];
};

export const getName = (lastUrl) => {
    let urlArr = lastUrl.split("/");
    let componentArr = "";
    if (urlArr[1] !== "") {
        for (let i = 1; i < urlArr.length; i++) {
            let url = urlArr[i];
            componentArr += " / " + url[0].toUpperCase() + "" + url.slice(1);
        }
    }
    return componentArr;
};

/**
 *
 * @param {coockie_name} name
 * @param {coockie_value} value
 * @param {exprires} days
 */
function setCookie(name, value, days) {
    var expires = "";
    if (days) {
        var date = new Date();
        date.setTime(date.getTime() + days * 24 * 60 * 60 * 1000);
        expires = "; expires=" + date.toUTCString();
    }
    document.cookie = name + "=" + (value || "") + expires + "; path=/";
}

/**
 *
 * @param {coockie_name} name
 * @returns
 */
function getCookie(name) {
    var nameEQ = name + "=";
    var ca = document.cookie.split(";");
    for (var i = 0; i < ca.length; i++) {
        var c = ca[i];
        while (c.charAt(0) === " ") c = c.substring(1, c.length);
        if (c.indexOf(nameEQ) === 0) return c.substring(nameEQ.length, c.length);
    }
    return null;
}

/**
 *
 * @param {coockie_name} name
 */
function eraseCookie(name) {
    document.cookie = name + "=; Path=/; Expires=Thu, 01 Jan 1970 00:00:01 GMT;";
}

var errorCallback = function (error) {
    var errorMessage = "Unknown error";
    switch (error.code) {
        case 1:
            errorMessage = "Permission denied";
            break;
        case 2:
            errorMessage = "Position unavailable";
            break;
        case 3:
            errorMessage = "Timeout";
            break;
        default:
            errorMessage = "Timeout";
    }
    console.log(errorMessage);
};

var options = {
    enableHighAccuracy: true,
    timeout: 3000,
    maximumAge: 0,
};

/**
 * get location data of user.
 * @param {window.navigator} navigator
 */
export const setUserAddress = (navigator) => {
    if (navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(
            getLocationData,
            errorCallback,
            options
        );
    } else {
        throw new Error("Geolocation is not supported by this browser.");
    }
};

/**
 * Current location data
 * @param {position} position
 */
let userAddress = {};

function getLocationData(position) {
    var latitude = position.coords.latitude;
    var longitude = position.coords.longitude;
    var request = new XMLHttpRequest();

    var method = "GET";
    var url =
        "https://api.bigdatacloud.net/data/reverse-geocode-client?latitude=" +
        latitude +
        "&longitude=" +
        longitude +
        "&localityLanguage=en";
    var async = true;

    request.open(method, url, async);
    request.onreadystatechange = function () {
        if (request.readyState === 4 && request.status === 200) {
            let userData = JSON.parse(request.responseText);
            userAddress["continent"] = userData.continent;
            userAddress["countryName"] = userData.countryName;
            userAddress["locality"] = userData.locality;
            userAddress["principalSubdivision"] = userData.principalSubdivision;
            userAddress["city"] = userData.localityInfo.administrative[1].isoName;
        }
    };

    request.send();
}

/**
 * Get user browser data. window.navigator object's data. loop throw the object and get all string
 * and boolean data
 * @param {navigator} navigator
 * @returns
 */
export const getUserBrowserData = (navigator) => {
    let browserData = {};
    for (var key in navigator) {
        if (
            typeof navigator[key] === "string" ||
            typeof navigator[key] === "boolean"
        ) {
            browserData[key] = navigator[key];
        }
    }

    return browserData;
};
/**
 * city, country, division, locality etc.
 * @returns user location data
 */
export const getUserAddress = () => {
    return userAddress;
};
/**
 * set sessionStorage
 * @param {object} data data object with key and value
 */
export const setSessionStorage = (data) => {
    if (typeof data === "object") {
        Object.keys(data).map((key) => {
            if (data[key]) {
                window.sessionStorage.setItem(key, data[key]);
            }
        });
    }
};
/**
 *
 * @param {array} keys session storage keys is array.
 */
export const getSessionStorage = (keys = []) => {
    let sessionData = {};
    if (typeof keys === "array" && keys.length) {
        for (let i = 0; i < keys.length; i++) {
            sessionData[keys[i]] = window.sessionStorage.getItem(keys[i]);
        }
    } else {
        let session = window.sessionStorage;
        for (let key in session) {
            let keyData = window.sessionStorage.getItem(key);
            if (keyData) {
                sessionData[key] = keyData;
            }
        }
    }

    return sessionData;
};
/**
 * Set localStorage
 * @param {object} data data object with key and value
 */
export const setLocalStorage = (data) => {
    if (
        data === "undefined" ||
        data === null ||
        data === "" ||
        Array.isArray(data) ||
        typeof data === "string" ||
        (typeof data === "object" && Object.keys(data).length === 0)
    )
        return;
    Object.keys(data).map((key) => {
        if (data[key]) {
            window.localStorage.setItem(key, data[key]);
        }
    });

    let storageData = {};
    let storage = window.localStorage;
    for (let key in storage) {
        if (data.hasOwnProperty(key)) {
            let keyData = window.localStorage.getItem(key);
            if (keyData) {
                storageData[key] = keyData;
            }
        }
    }

    return storageData;
};

/**
 *
 * @param {array} keys local storage keys is array.
 */
export const getLocalStorage = (keys = []) => {
    let localData = {};
    if (Array.isArray(keys) && keys.length) {
        for (let i = 0; i < keys.length; i++) {
            localData[keys[i]] = window.localStorage.getItem(keys[i]);
        }
    } else {
        let storage = window.localStorage;
        for (let key in storage) {
            let keyData = window.localStorage.getItem(key);
            if (keyData) {
                localData[key] = keyData;
            }
        }
    }

    return localData;
};

export const authenTicateUser = () => {
    const Auth = {
        session: getSessionStorage(),
        storage: getLocalStorage(),
    };
    if (
        (Auth.session.email === undefined && Auth.storage.email === undefined) ||
        (Auth.session.password === undefined && Auth.storage.password === undefined)
    ) {
        window.location.href = process.env.REACT_APP_URL + "/login";
    }
};

export const getUserName = () => {
    return window.sessionStorage.getItem("email")
        ? window.sessionStorage.getItem("email").split("@")[0]
        : window.localStorage.getItem("email")
            ? window.localStorage.getItem("email").split("@")[0]
            : "";
};
export const logout = () => {
    window.localStorage.removeItem("email");
    window.localStorage.removeItem("password");
    window.sessionStorage.removeItem("email");
    window.sessionStorage.removeItem("password");

    window.location.href = process.env.REACT_APP_URL + "/login";
};

export const hideMenuOnScroll = () => {
    if (window.innerWidth > 991) {
        window.onscroll = function () {
            if (window.pageYOffset >= 1800) {
                document.getElementById("header").style.display = "none";
                document.getElementById("header").className = "";
            } else {
                document.getElementById("header").style.display = "block";
                document.getElementById("header").className =
                    "d-flex flex-column justify-content-center";
            }
        };
    }
};

export const getFormattedDate = () => {
    var months = [
        "Jan",
        "Feb",
        "Mar",
        "Apr",
        "May",
        "Jun",
        "Jul",
        "Aug",
        "Sep",
        "Oct",
        "Nov",
        "Dec",
    ];
    var days = [
        "Sunday",
        "Monday",
        "Tuesday",
        "Wednesday",
        "Thursday",
        "Friday",
        "Saturday",
    ];
    var d = new Date();
    var day = days[d.getDay()];
    var hr = d.getHours();
    var min = d.getMinutes();
    if (min < 10) {
        min = "0" + min;
    }
    var ampm = "am";
    if (hr > 12) {
        hr -= 12;
        ampm = "pm";
    }
    var date = d.getDate();
    var month = months[d.getMonth()];
    var year = d.getFullYear();
    var x = document.getElementById("time");

    return day + " " + hr + ":" + min + ampm + " " + date + " " + month + " " + year;
};

/**
 * Get ifram content
 */
export const getIframeContent = (textareaIndex) => {
    let textareaId = document
        .getElementsByTagName("textarea")[textareaIndex]
        .getAttribute("id");
    let iframeContent = document.getElementById(textareaId + "_ifr").contentWindow
        .document.body.innerHTML;

    return iframeContent;
};


export const isPro = (hasPro, isProLicenseActive) => {
    return hasPro && isProLicenseActive;
}


const unsecuredCopyToClipboard = (text) => {
    const textArea = document.createElement("textarea");
    textArea.value = text;
    document.body.appendChild(textArea);
    textArea.focus();
    textArea.select();
    try {
        document.execCommand('copy')
        alert('Copied')

    } catch (err) {
        console.error('Unable to copy to clipboard', err)
    }

    document.body.removeChild(textArea)
};


/**
 * Copies the text passed as param to the system clipboard
 * Check if using HTTPS and navigator.clipboard is available
 * Then uses standard clipboard API, otherwise uses fallback
 */
export const copyToClipBoard = (id, shouldSelect = true, message = "Copied", callBack = alert) => {
    /* Get the text field */
    var copyText = document.getElementById(id);

    /* Select the text field */
    if (shouldSelect) {
        copyText.select();
        copyText.setSelectionRange(0, 99999);
    }

    if (window.isSecureContext && navigator.clipboard) {
        /* Copy the text inside the text field */
        navigator.clipboard
            .writeText(copyText.value)
            .then(() => {
                // toast('Copied the text: ' + copyText.value);
                callBack(message)
            })
            .catch((e) => {
                callBack("Something went wrong! " + e.errorMessage());
                // toast('Something went wrong! ');
            });
    } else {
        unsecuredCopyToClipboard(copyText.value);
    }

};


export const gttsSupportedLanguages = () => {
    return {
        // ── African ─────────────────────────────────────────────────────────
        'af':    'Afrikaans',
        'am':    'Amharic',
        'sw':    'Swahili',

        // ── Arabic ──────────────────────────────────────────────────────────
        'ar':    'Arabic',

        // ── Armenian ────────────────────────────────────────────────────────
        'hy':    'Armenian',

        // ── Basque / Catalan / Galician ─────────────────────────────────────
        'eu':    'Basque',
        'ca':    'Catalan',
        'gl':    'Galician',

        // ── Chinese ─────────────────────────────────────────────────────────
        'zh':        'Chinese',
        'zh-cn':     'Chinese (Mandarin/China)',
        'zh-tw':     'Chinese (Mandarin/Taiwan)',
        'zh-yue':    'Chinese (Cantonese)',
        'yue-hant-hk': 'Chinese Cantonese (Hong Kong)',

        // ── Dutch ───────────────────────────────────────────────────────────
        'nl':    'Dutch',

        // ── English ─────────────────────────────────────────────────────────
        'en':    'English',
        'en-au': 'English (Australia)',
        'en-in': 'English (India)',
        'en-ng': 'English (Nigeria)',
        'en-uk': 'English (United Kingdom)',
        'en-us': 'English (United States)',

        // ── French ──────────────────────────────────────────────────────────
        'fr':    'French',
        'fr-ca': 'French (Canada)',

        // ── German ──────────────────────────────────────────────────────────
        'de':    'German',

        // ── Greek ───────────────────────────────────────────────────────────
        'el':    'Greek',

        // ── Hebrew ──────────────────────────────────────────────────────────
        'he':    'Hebrew',

        // ── Hungarian ───────────────────────────────────────────────────────
        'hu':    'Hungarian',

        // ── Icelandic ───────────────────────────────────────────────────────
        'is':    'Icelandic',

        // ── Indonesian / Malay ──────────────────────────────────────────────
        'id':    'Indonesian',
        'ms':    'Malay',

        // ── Italian ─────────────────────────────────────────────────────────
        'it':    'Italian',

        // ── Japanese ────────────────────────────────────────────────────────
        'ja':    'Japanese',

        // ── Korean ──────────────────────────────────────────────────────────
        'ko':    'Korean',

        // ── Latin ───────────────────────────────────────────────────────────
        'la':    'Latin',

        // ── Macedonian ──────────────────────────────────────────────────────
        'mk':    'Macedonian',

        // ── Portuguese ──────────────────────────────────────────────────────
        'pt':    'Portuguese',
        'pt-br': 'Portuguese (Brazil)',
        'pt-pt': 'Portuguese (Portugal)',

        // ── Romanian ────────────────────────────────────────────────────────
        'ro':    'Romanian',

        // ── Russian ─────────────────────────────────────────────────────────
        'ru':    'Russian',

        // ── Scandinavian ────────────────────────────────────────────────────
        'da':    'Danish',
        'fi':    'Finnish',
        'no':    'Norwegian',
        'sv':    'Swedish',

        // ── Slavic ──────────────────────────────────────────────────────────
        'bg':    'Bulgarian',
        'bg-bg': 'Bulgarian (Bulgaria)',
        'bs':    'Bosnian',
        'hr':    'Croatian',
        'cs':    'Czech',
        'lv':    'Latvian',
        'lt':    'Lithuanian',
        'pl':    'Polish',
        'sr':    'Serbian',
        'sk':    'Slovak',
        'uk':    'Ukrainian',

        // ── South Asian ─────────────────────────────────────────────────────
        'bn':    'Bengali',
        'gu':    'Gujarati',
        'hi':    'Hindi',
        'kn':    'Kannada',
        'ml':    'Malayalam',
        'mr':    'Marathi',
        'ne':    'Nepali',
        'pa':    'Punjabi',
        'si':    'Sinhala',
        'ta':    'Tamil',
        'te':    'Telugu',
        'ur':    'Urdu',

        // ── Southeast Asian ─────────────────────────────────────────────────
        'fil-ph': 'Filipino (Philippines)',
        'jv':    'Javanese',
        'km':    'Khmer',
        'my':    'Burmese',
        'su':    'Sundanese',

        // ── Spanish ─────────────────────────────────────────────────────────
        'es':    'Spanish',
        'es-ar': 'Spanish (Argentina)',
        'es-es': 'Spanish (Spain)',
        'es-us': 'Spanish (United States)',

        // ── Thai ────────────────────────────────────────────────────────────
        'th':    'Thai',

        // ── Turkish ─────────────────────────────────────────────────────────
        'tr':    'Turkish',

        // ── Vietnamese ──────────────────────────────────────────────────────
        'vi':    'Vietnamese',

        // ── Welsh ───────────────────────────────────────────────────────────
        'cy':    'Welsh',

        // ── Estonian ────────────────────────────────────────────────────────
        'et':    'Estonian',

        // ── Albanian ────────────────────────────────────────────────────────
        'sq':    'Albanian',
    }
}

/**
 * Check if all keys in an object are numeric.
 *
 * @param {Object} obj - The object to check.
 * @return {boolean} True if all keys are numeric, false otherwise.
 */
export const areAllKeysNumeric = (obj) => {
    return Object.keys(obj).every(key => {
        return !isNaN(Number(key))
    });
}

export function isObject(value) {
    return value && typeof value === 'object' && !Array.isArray(value);
}

export const chatGPTLanguages = () => {
    return {
        af: "Afrikaans",
        ar: "Arabic",
        hy: "Armenian",
        az: "Azerbaijani",
        be: "Belarusian",
        bs: "Bosnian",
        bg: "Bulgarian",
        ca: "Catalan",
        zh: "Chinese",
        hr: "Croatian",
        cs: "Czech",
        da: "Danish",
        nl: "Dutch",
        en: "English",
        et: "Estonian",
        fi: "Finnish",
        fr: "French",
        gl: "Galician",
        de: "German",
        el: "Greek",
        he: "Hebrew",
        hi: "Hindi",
        hu: "Hungarian",
        is: "Icelandic",
        id: "Indonesian",
        it: "Italian",
        ja: "Japanese",
        kn: "Kannada",
        kk: "Kazakh",
        ko: "Korean",
        lv: "Latvian",
        lt: "Lithuanian",
        mk: "Macedonian",
        ms: "Malay",
        mr: "Marathi",
        mi: "Maori",
        ne: "Nepali",
        no: "Norwegian",
        fa: "Persian",
        pl: "Polish",
        pt: "Portuguese",
        ro: "Romanian",
        ru: "Russian",
        sr: "Serbian",
        sk: "Slovak",
        sl: "Slovenian",
        es: "Spanish",
        sw: "Swahili",
        sv: "Swedish",
        tl: "Tagalog",
        ta: "Tamil",
        th: "Thai",
        tr: "Turkish",
        uk: "Ukrainian",
        ur: "Urdu",
        vi: "Vietnamese",
        cy: "Welsh"
    };
}

export const CHATGPT_CLASSIC_VOICES = ['alloy', 'echo', 'fable', 'nova', 'onyx', 'shimmer'];

export const GPT4O_MINI_TTS_VOICES = [
    'alloy', 'ash', 'ballad', 'cedar', 'coral', 'echo',
    'fable', 'marin', 'nova', 'onyx', 'sage', 'shimmer', 'verse'
];

export const chatGPTInstructionPresets = (languageName) => {
    const { __ } = wp.i18n;
    return [
        {
            key: 'native',
            /* translators: %s: language name e.g. "Italian" */
            label: __('Native speaker', 'text-to-audio'),
            value: `Speak as a native ${languageName} speaker with natural pronunciation and intonation.`,
        },
        {
            key: 'slow',
            label: __('Slow and clear', 'text-to-audio'),
            value: `Speak slowly and clearly in ${languageName}, enunciating each word distinctly.`,
        },
        {
            key: 'warm',
            label: __('Warm and friendly', 'text-to-audio'),
            value: `Speak in a warm, friendly tone as a native ${languageName} speaker.`,
        },
        {
            key: 'newsreader',
            label: __('Professional newsreader', 'text-to-audio'),
            value: `Read like a professional ${languageName} news anchor with clear, authoritative delivery.`,
        },
        {
            key: 'storyteller',
            label: __('Storyteller', 'text-to-audio'),
            value: `Narrate like a ${languageName} storyteller with expressive, engaging delivery.`,
        },
        {
            key: 'custom',
            label: __('Custom', 'text-to-audio'),
            value: '',
        },
    ];
};


export const getMultilingualActiveLanguages = (ttsObjPro) => {
    // Initialize an empty object
    let languageObject = {};
    if (ttsObjPro?.compatible?.['gtranslate/gtranslate.php']) {
        let gtranslateActiveLanguages = ttsObjPro?.compatible?.['gtranslate/gtranslate.php']?.allowed_languages;
        // Populate the object using a loop
        for (const langCode of gtranslateActiveLanguages) {
            languageObject[langCode] = langCode;
        }
    } else if (ttsObjPro?.compatible?.['sitepress-multilingual-cms/sitepress.php']) {
        let gtranslateActiveLanguages = ttsObjPro?.compatible?.['sitepress-multilingual-cms/sitepress.php']?.active_languages;

        let active_languages = Object.keys(gtranslateActiveLanguages);

        // Populate the object using a loop
        for (const langCode of active_languages) {
            languageObject[langCode] = gtranslateActiveLanguages[langCode].english_name;
        }
    } else if (ttsObjPro?.compatible?.['translatepress-multilingual/index.php']) {
        let activeLanguages = ttsObjPro?.compatible?.['translatepress-multilingual/index.php']?.data;
        // Populate the object using a loop
        for (const langCode of activeLanguages) {
            languageObject[langCode] = langCode;
        }
    }

    return languageObject;
}