function filesMatchAcceptedExtensions(files, accept) {
    const allowed = new Set(accept.split(','));
    return Array.from(files).every(file => {
        // Match the server's trailing filename cleanup and JPEG alias.
        const name = file.name.replace(/[. \t\r\n\x00\x0b]+$/u, '').toLowerCase();
        const separator = name.lastIndexOf('.');
        if (separator === -1) return false;
        const extension = name.slice(separator);
        return allowed.has(extension === '.jpeg' ? '.jpg' : extension);
    });
}
